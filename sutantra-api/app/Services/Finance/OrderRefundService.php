<?php

namespace App\Services\Finance;

use App\Models\Order;
use App\Models\OrderRefund;
use App\Models\Payment;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Order Refunds module.
 *
 * Orders and customer payments remain owned by their existing workflows; this
 * service only reads them. order_refunds is the sole source of truth for every
 * refund: PENDING reserves an amount, COMPLETED finalises the refund record,
 * and FAILED/CANCELLED release the reservation. No refund lifecycle action
 * writes to finance_transactions.
 */
final class OrderRefundService
{
    public function __construct(
        private readonly FinanceAuditService $audit,
        private readonly FinanceTestingSettingService $testing
    ) {
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function index(array $filters): array
    {
        $orders = $this->filteredOrderQuery($filters)
            ->get()
            ->map(fn (Order $order): array => $this->orderPayload($order))
            ->filter(static fn (array $order): bool => Money::toMinor($order['maximumRefundable']) > 0);

        $refundStatus = ! empty($filters['refund_status'])
            ? strtoupper(trim((string) $filters['refund_status']))
            : null;

        if ($refundStatus !== null) {
            $orders = $orders->filter(static fn (array $order): bool => $order['refundStatus'] === $refundStatus);
        }

        $orders = $orders->values();
        $perPage = max(1, min(100, (int) ($filters['per_page'] ?? 20)));
        $page = max(1, (int) ($filters['page'] ?? 1));
        $total = $orders->count();
        $lastPage = max(1, (int) ceil($total / $perPage));

        return [
            'success' => true,
            'data' => $orders->slice(($page - 1) * $perPage, $perPage)->values()->all(),
            'meta' => [
                'currentPage' => min($page, $lastPage),
                'lastPage' => $lastPage,
                'perPage' => $perPage,
                'total' => $total,
            ],
            'summary' => $this->summarizeOrders($orders),
        ];
    }

    /**
     * Orders with a successful payment and an unreserved refundable balance.
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function eligibleOrders(array $filters): array
    {
        $orders = $this->filteredOrderQuery($filters)
            ->get()
            ->map(fn (Order $order): array => $this->orderPayload($order))
            ->filter(static fn (array $order): bool => Money::toMinor($order['availableForRefund']) > 0)
            ->values();

        $perPage = max(1, min(100, (int) ($filters['per_page'] ?? 20)));
        $page = max(1, (int) ($filters['page'] ?? 1));
        $total = $orders->count();
        $lastPage = max(1, (int) ceil($total / $perPage));

        return [
            'success' => true,
            'data' => $orders->slice(($page - 1) * $perPage, $perPage)->values()->all(),
            'meta' => [
                'currentPage' => min($page, $lastPage),
                'lastPage' => $lastPage,
                'perPage' => $perPage,
                'total' => $total,
            ],
            'summary' => $this->summarizeOrders($orders),
        ];
    }

    /** Only cancelled orders with at least one successful payment are refundable. */
    private function filteredOrderQuery(array $filters): Builder
    {
        $query = Order::query()
            ->with(['payments', 'refunds'])
            ->where('orders.status', Order::STATUS_CANCELLED)
            ->whereHas('payments', function (Builder $payments): void {
                $payments->where(static function (Builder $payment): void {
                    $payment->where('payments.status', Payment::STATUS_PAID)
                        ->orWhere('payments.payment_status', Payment::STATUS_PAID);
                })->where('payments.amount', '>', 0);
            });

        $this->applyOrderFilters($query, $filters);

        return $query->orderByDesc('orders.created_at')->orderByDesc('orders.id');
    }

    /**
     * @return array<string, mixed>
     */
    public function eligibleOrderDetail(int $orderId): array
    {
        $order = Order::query()
            ->with(['payments', 'refunds'])
            ->findOrFail($orderId);

        if (! $this->isCancelledOrder($order)) {
            $this->validationFail('Only a cancelled order can be refunded.', 'order_id');
        }
        if (! $order->payments->contains(fn (Payment $payment): bool => $this->isSuccessfulPayment($payment))) {
            $this->validationFail('The order has no successful payment to refund.', 'order_id');
        }

        return [
            'success' => true,
            'data' => $this->orderPayload($order),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function show(OrderRefund $refund): array
    {
        return [
            'success' => true,
            'data' => $this->refundPayload($this->loadRefund($refund)),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function store(array $data, User $actor): array
    {
        $orderId = (int) ($data['order_id'] ?? 0);
        $paymentId = (int) ($data['payment_id'] ?? 0);
        $amountMinor = Money::toMinor($data['amount'] ?? 0);
        $refundDate = trim((string) ($data['refund_date'] ?? ''));
        $method = strtoupper(trim((string) ($data['refund_method'] ?? '')));
        $reason = strtoupper(trim((string) ($data['reason'] ?? '')));
        $reference = $this->nullableString($data['reference'] ?? null);
        $notes = $this->nullableString($data['notes'] ?? null);
        $submissionToken = $this->nullableString($data['submission_token'] ?? null) ?? '';
        $explicitKey = $this->nullableString($data['idempotency_key'] ?? null);

        if ($amountMinor <= 0) {
            $this->validationFail('Refund amount must be greater than zero.', 'amount');
        }
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $refundDate)) {
            $this->validationFail('A valid refund date is required.', 'refund_date');
        }
        [$year, $month, $day] = array_map('intval', explode('-', $refundDate));
        if (! checkdate($month, $day, $year)) {
            $this->validationFail('A valid refund date is required.', 'refund_date');
        }
        if (! in_array($method, OrderRefund::METHODS, true)) {
            $this->validationFail('A valid refund method is required.', 'refund_method');
        }
        if (! in_array($reason, OrderRefund::REASONS, true)) {
            $this->validationFail('A valid refund reason is required.', 'reason');
        }
        if ($method === OrderRefund::BANK_TRANSFER && $reference === null) {
            $this->validationFail('A reference is required for a bank transfer refund.', 'reference');
        }

        $order = Order::query()->find($orderId);
        if ($order === null) {
            $this->validationFail('The order does not exist.', 'order_id');
        }
        if (! $this->isCancelledOrder($order)) {
            $this->validationFail('Only a cancelled order can be refunded.', 'order_id');
        }
        $payment = Payment::query()->find($paymentId);
        if ($payment === null) {
            $this->validationFail('The payment does not exist.', 'payment_id');
        }
        if ((int) $payment->order_id !== $orderId) {
            $this->validationFail('The payment does not belong to the selected order.', 'payment_id');
        }
        if (! $this->isSuccessfulPayment($payment)) {
            $this->validationFail('Only a successful payment can be refunded.', 'payment_id');
        }

        $currency = strtoupper(trim((string) ($payment->currency ?: $order->currency ?: 'INR')));
        $idempotencyKey = $explicitKey ?? $this->deriveIdempotencyKey(
            $orderId,
            $paymentId,
            $amountMinor,
            $refundDate,
            $method,
            $reference,
            $reason,
            $notes,
            $currency,
            $submissionToken,
            $actor
        );

        if ($idempotencyKey !== null) {
            $existing = $this->findByIdempotencyKey($idempotencyKey);
            if ($existing !== null) {
                return $this->replay($existing);
            }
        }

        try {
            $refund = DB::transaction(function () use (
                $orderId,
                $paymentId,
                $amountMinor,
                $refundDate,
                $method,
                $reference,
                $reason,
                $notes,
                $currency,
                $idempotencyKey,
                $actor
            ) {
                // Serializes concurrent submissions against the same order and
                // payment. The order lock is what enforces the order-level cap
                // when more than one successful payment exists.
                $order = Order::query()->whereKey($orderId)->lockForUpdate()->firstOrFail();
                if (! $this->isCancelledOrder($order)) {
                    $this->validationFail('Only a cancelled order can be refunded.', 'order_id');
                }

                $payment = Payment::query()->whereKey($paymentId)->lockForUpdate()->firstOrFail();

                if ((int) $payment->order_id !== $orderId) {
                    $this->validationFail('The payment does not belong to the selected order.', 'payment_id');
                }
                if (! $this->isSuccessfulPayment($payment)) {
                    $this->validationFail('Only a successful payment can be refunded.', 'payment_id');
                }

                if ($idempotencyKey !== null) {
                    $existing = $this->findByIdempotencyKey($idempotencyKey);
                    if ($existing !== null) {
                        return $existing;
                    }
                }

                $paymentAvailableMinor = max(
                    0,
                    Money::toMinor($payment->amount) - $this->reservedMinor($paymentId)
                );
                $orderBalance = $this->orderRefundBalance($order);
                $availableMinor = min($paymentAvailableMinor, $orderBalance['availableMinor']);

                if ($availableMinor <= 0) {
                    $this->validationFail('This order has no available refundable amount.', 'payment_id');
                }
                if ($amountMinor > $availableMinor) {
                    $this->validationFail('Refund amount cannot exceed the available refundable amount.', 'amount');
                }

                $refund = OrderRefund::create([
                    'order_id' => $orderId,
                    'payment_id' => $paymentId,
                    'refund_date' => $refundDate,
                    'amount' => Money::fromMinor($amountMinor),
                    'currency' => $currency !== '' ? $currency : 'INR',
                    'refund_method' => $method,
                    'reference' => $reference,
                    'reason' => $reason,
                    'notes' => $notes,
                    'status' => OrderRefund::STATUS_PENDING,
                    'is_test' => $this->testing->isTesting(),
                    'idempotency_key' => $idempotencyKey,
                    'created_by' => $actor->id,
                ]);

                $this->audit->record(
                    'ORDER_REFUND_RECORDED',
                    'order_refund',
                    $refund->id,
                    $actor,
                    null,
                    $this->refundSnapshot($refund)
                );

                return $refund;
            });
        } catch (UniqueConstraintViolationException $exception) {
            if ($idempotencyKey !== null) {
                $existing = $this->findByIdempotencyKey($idempotencyKey);
                if ($existing !== null) {
                    return $this->replay($existing);
                }
            }

            throw $exception;
        }

        return [
            'success' => true,
            'replayed' => false,
            'data' => $this->refundPayload($this->loadRefund($refund)),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function complete(OrderRefund $refund, User $actor): array
    {
        $result = DB::transaction(function () use ($refund, $actor) {
            // Same lock order as store(): order, then payment. This keeps the
            // order-level cap safe even when several payments exist.
            $order = Order::query()->whereKey($refund->order_id)->lockForUpdate()->firstOrFail();
            $locked = OrderRefund::query()->whereKey($refund->id)->lockForUpdate()->firstOrFail();

            if ($locked->status === OrderRefund::STATUS_COMPLETED) {
                return ['refund' => $locked, 'replayed' => true];
            }
            if ($locked->status !== OrderRefund::STATUS_PENDING) {
                $this->validationFail('Only a pending refund can be completed.', 'refund');
            }
            if (! $this->isCancelledOrder($order)) {
                $this->validationFail('Only a cancelled order can be refunded.', 'order');
            }

            $payment = Payment::query()->whereKey($locked->payment_id)->lockForUpdate()->firstOrFail();
            if ((int) $payment->order_id !== (int) $locked->order_id) {
                $this->validationFail('The payment does not belong to the refunded order.', 'payment');
            }
            if (! $this->isSuccessfulPayment($payment)) {
                $this->validationFail('Only a successful payment can be refunded.', 'payment');
            }

            // Exclude this row: its own PENDING amount is the reservation being
            // consumed, while other PENDING rows still block the balance.
            $paymentAvailableMinor = max(
                0,
                Money::toMinor($payment->amount) - $this->reservedMinor((int) $payment->id, (int) $locked->id)
            );
            $orderBalance = $this->orderRefundBalance($order, (int) $locked->id);
            $availableMinor = min($paymentAvailableMinor, $orderBalance['availableMinor']);
            $amountMinor = Money::toMinor($locked->amount);
            if ($amountMinor <= 0 || $amountMinor > $availableMinor) {
                $this->validationFail('Refund amount cannot exceed the available refundable amount.', 'amount');
            }

            $before = $this->refundSnapshot($locked);

            // Completion only finalises the refund row. It must not create,
            // update or synchronise any finance_transactions record.
            $locked->update([
                'status' => OrderRefund::STATUS_COMPLETED,
                'completed_by' => $actor->id,
                'completed_at' => now(),
            ]);
            $locked->refresh();

            $this->audit->record(
                'ORDER_REFUND_COMPLETED',
                'order_refund',
                $locked->id,
                $actor,
                $before,
                $this->refundSnapshot($locked)
            );

            return ['refund' => $locked, 'replayed' => false];
        });

        return [
            'success' => true,
            'replayed' => $result['replayed'],
            'data' => $this->refundPayload($this->loadRefund($result['refund'])),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function fail(OrderRefund $refund, User $actor, string $reason): array
    {
        return $this->changeTo(
            $refund,
            $actor,
            OrderRefund::STATUS_FAILED,
            'ORDER_REFUND_FAILED',
            $reason
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function cancel(OrderRefund $refund, User $actor, string $reason): array
    {
        return $this->changeTo(
            $refund,
            $actor,
            OrderRefund::STATUS_CANCELLED,
            'ORDER_REFUND_CANCELLED',
            $reason
        );
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    private function applyOrderFilters(Builder $query, array $filters): void
    {
        $orderFrom = $filters['order_from'] ?? $filters['from'] ?? null;
        $orderTo = $filters['order_to'] ?? $filters['to'] ?? null;

        if (! empty($orderFrom)) {
            $query->whereDate('orders.created_at', '>=', $orderFrom);
        }
        if (! empty($orderTo)) {
            $query->whereDate('orders.created_at', '<=', $orderTo);
        }

        if (! empty($filters['refund_from']) || ! empty($filters['refund_to'])) {
            $query->whereHas('refunds', function (Builder $refunds) use ($filters): void {
                if (! empty($filters['refund_from'])) {
                    $refunds->whereDate('order_refunds.refund_date', '>=', $filters['refund_from']);
                }
                if (! empty($filters['refund_to'])) {
                    $refunds->whereDate('order_refunds.refund_date', '<=', $filters['refund_to']);
                }
            });
        }

        if (! empty($filters['customer'])) {
            $term = '%'.trim((string) $filters['customer']).'%';
            $query->where('orders.customer_name', 'like', $term);
        }

        if (! empty($filters['search'])) {
            $term = '%'.trim((string) $filters['search']).'%';
            $query->where(static function (Builder $query) use ($term): void {
                $query->where('orders.order_number', 'like', $term)
                    ->orWhere('orders.customer_name', 'like', $term)
                    ->orWhere('orders.customer_phone', 'like', $term)
                    ->orWhereHas('payments', static function (Builder $payment) use ($term): void {
                        $payment->where('payment_number', 'like', $term)
                            ->orWhere('payment_reference', 'like', $term);
                    });
            });
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function orderPayload(Order $order): array
    {
        $payments = $order->relationLoaded('payments') ? $order->payments : $order->payments()->get();
        $refunds = $order->relationLoaded('refunds') ? $order->refunds : $order->refunds()->get();

        $successful = $payments->filter(fn (Payment $payment): bool => $this->isSuccessfulPayment($payment))
            ->values();
        $successfulIds = $successful->map(static fn (Payment $payment): int => (int) $payment->id)->all();
        $relevant = $refunds->filter(static fn (OrderRefund $refund): bool => in_array(
            (int) $refund->payment_id,
            $successfulIds,
            true
        ))->values();

        $orderPriceMinor = $this->orderPriceMinor($order);
        $paidMinor = $successful->sum(static fn (Payment $payment): int => Money::toMinor($payment->amount));
        $maximumMinor = min($orderPriceMinor, $paidMinor);
        $completedMinor = $this->statusTotalMinor($relevant, OrderRefund::STATUS_COMPLETED);
        $pendingMinor = $this->statusTotalMinor($relevant, OrderRefund::STATUS_PENDING);
        $remainingMinor = max(0, $maximumMinor - $completedMinor);
        $availableMinor = max(0, $remainingMinor - $pendingMinor);
        $refundStatus = $this->orderRefundStatus($relevant, $maximumMinor, $completedMinor, $pendingMinor, $availableMinor);

        // Allocate the order price across successful payments so each payment
        // shows the portion of it that is actually refundable.
        $paymentPayloads = [];
        $unallocatedPriceMinor = $orderPriceMinor;
        foreach ($successful->sortBy('id') as $payment) {
            $paymentMinor = Money::toMinor($payment->amount);
            $eligibleMinor = min($paymentMinor, max(0, $unallocatedPriceMinor));
            $unallocatedPriceMinor -= $eligibleMinor;
            $paymentPayloads[] = $this->paymentPayload($payment, $relevant, $eligibleMinor);
        }

        return [
            'id' => $order->id,
            'orderNumber' => $order->order_number,
            'customerName' => $order->customer_name,
            'customerPhone' => $order->customer_phone,
            'orderStatus' => $order->status,
            'paymentStatus' => $order->payment_status,
            'currency' => $order->currency,
            'orderDate' => $order->created_at?->toDateString(),
            'orderPrice' => Money::fromMinor($orderPriceMinor),
            'eligiblePaidAmount' => Money::fromMinor($maximumMinor),
            'originalAmount' => Money::fromMinor($paidMinor),
            'maximumRefundable' => Money::fromMinor($maximumMinor),
            'completedRefunds' => Money::fromMinor($completedMinor),
            'remainingRefundable' => Money::fromMinor($remainingMinor),
            'pendingReservations' => Money::fromMinor($pendingMinor),
            'availableForRefund' => Money::fromMinor($availableMinor),
            'refundStatus' => $refundStatus,
            'payments' => $paymentPayloads,
            'refunds' => $relevant->sortByDesc('id')->map(fn (OrderRefund $refund): array => $this->refundPayload($refund))
                ->values()
                ->all(),
        ];
    }

    private function orderRefundStatus(
        Collection $refunds,
        int $maximumMinor,
        int $completedMinor,
        int $pendingMinor,
        int $availableMinor
    ): string {
        if ($pendingMinor > 0) {
            return 'PENDING';
        }
        if ($maximumMinor > 0 && $availableMinor <= 0 && $completedMinor > 0) {
            return OrderRefund::STATUS_COMPLETED;
        }
        if ($completedMinor > 0) {
            return 'PARTIALLY_REFUNDED';
        }
        if ($refunds->contains(static fn (OrderRefund $refund): bool => $refund->status === OrderRefund::STATUS_FAILED)) {
            return OrderRefund::STATUS_FAILED;
        }
        if ($refunds->contains(static fn (OrderRefund $refund): bool => $refund->status === OrderRefund::STATUS_CANCELLED)) {
            return OrderRefund::STATUS_CANCELLED;
        }

        return 'NOT_REFUNDED';
    }

    /**
     * Only the original order price is refundable. Delivery charges, tax and
     * other additional charges are excluded. When the order has no item
     * subtotal, fall back to total amount minus the additional charges.
     */
    private function orderPriceMinor(Order $order): int
    {
        $subtotal = Money::toMinor($order->subtotal);
        $discount = Money::toMinor($order->discount_amount);

        if ($subtotal > 0) {
            return max(0, $subtotal - $discount);
        }

        return max(
            0,
            Money::toMinor($order->total_amount)
                - Money::toMinor($order->delivery_charge)
                - Money::toMinor($order->tax_amount)
        );
    }

    /**
     * Order-level balance: min(order price, successful payments) minus all
     * completed and pending refunds. A refund is never limited only by its own
     * payment, so multiple payments cannot bypass the order maximum.
     *
     * @return array{maximumMinor: int, completedMinor: int, pendingMinor: int, remainingMinor: int, availableMinor: int}
     */
    private function orderRefundBalance(Order $order, ?int $excludeRefundId = null): array
    {
        $paidMinor = Payment::query()
            ->where('order_id', $order->id)
            ->get(['amount', 'status', 'payment_status'])
            ->filter(fn (Payment $payment): bool => $this->isSuccessfulPayment($payment))
            ->sum(static fn (Payment $payment): int => Money::toMinor($payment->amount));

        $maximumMinor = min($this->orderPriceMinor($order), (int) $paidMinor);

        $query = OrderRefund::query()
            ->where('order_id', $order->id)
            ->whereIn('status', [OrderRefund::STATUS_COMPLETED, OrderRefund::STATUS_PENDING]);

        if ($excludeRefundId !== null) {
            $query->where('id', '!=', $excludeRefundId);
        }

        $refunds = $query->get(['amount', 'status']);
        $completedMinor = $this->statusTotalMinor($refunds, OrderRefund::STATUS_COMPLETED);
        $pendingMinor = $this->statusTotalMinor($refunds, OrderRefund::STATUS_PENDING);
        $remainingMinor = max(0, $maximumMinor - $completedMinor);

        return [
            'maximumMinor' => $maximumMinor,
            'completedMinor' => $completedMinor,
            'pendingMinor' => $pendingMinor,
            'remainingMinor' => $remainingMinor,
            'availableMinor' => max(0, $remainingMinor - $pendingMinor),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function paymentPayload(Payment $payment, Collection $refunds, ?int $eligiblePaidMinor = null): array
    {
        $mine = $refunds->filter(static fn (OrderRefund $refund): bool =>
            (int) $refund->payment_id === (int) $payment->id)->values();

        $originalMinor = Money::toMinor($payment->amount);
        $completedMinor = $this->statusTotalMinor($mine, OrderRefund::STATUS_COMPLETED);
        $pendingMinor = $this->statusTotalMinor($mine, OrderRefund::STATUS_PENDING);
        $remainingMinor = max(0, $originalMinor - $completedMinor);

        return [
            'id' => $payment->id,
            'paymentNumber' => $payment->payment_number,
            'paymentReference' => $payment->payment_reference,
            'paymentMethod' => $payment->payment_method,
            'gateway' => $payment->gateway,
            'status' => $payment->status,
            'paymentStatus' => $payment->payment_status,
            'currency' => $payment->currency,
            'paymentDate' => $payment->created_at?->toDateString(),
            'originalAmount' => Money::fromMinor($originalMinor),
            'eligiblePaidAmount' => Money::fromMinor($eligiblePaidMinor ?? $originalMinor),
            'completedRefunds' => Money::fromMinor($completedMinor),
            'remainingRefundable' => Money::fromMinor($remainingMinor),
            'pendingReservations' => Money::fromMinor($pendingMinor),
            'availableForRefund' => Money::fromMinor(max(0, $remainingMinor - $pendingMinor)),
        ];
    }

    /**
     * @param  Collection<int, OrderRefund>  $refunds
     * @return array<string, mixed>
     */
    private function summarizeRefunds(Collection $refunds): array
    {
        $counts = array_fill_keys(OrderRefund::STATUSES, 0);
        $refundedMinor = 0;
        $pendingMinor = 0;

        foreach ($refunds as $refund) {
            $status = (string) $refund->status;
            $counts[$status] = ($counts[$status] ?? 0) + 1;
            $amountMinor = Money::toMinor($refund->amount);

            if ($status === OrderRefund::STATUS_COMPLETED) {
                $refundedMinor += $amountMinor;
            } elseif ($status === OrderRefund::STATUS_PENDING) {
                $pendingMinor += $amountMinor;
            }
        }

        return [
            'totalRefunds' => $refunds->count(),
            'pendingRefunds' => $counts[OrderRefund::STATUS_PENDING],
            'completedRefunds' => $counts[OrderRefund::STATUS_COMPLETED],
            'failedRefunds' => $counts[OrderRefund::STATUS_FAILED],
            'cancelledRefunds' => $counts[OrderRefund::STATUS_CANCELLED],
            'totalRefunded' => Money::fromMinor($refundedMinor),
            'totalPendingReservations' => Money::fromMinor($pendingMinor),
        ];
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $orders
     * @return array<string, mixed>
     */
    private function summarizeOrders(Collection $orders): array
    {
        $count = 0;
        $payments = 0;
        $orderPriceMinor = 0;
        $completedMinor = 0;
        $pendingMinor = 0;
        $remainingMinor = 0;
        $availableMinor = 0;
        $completedCount = 0;

        foreach ($orders as $order) {
            $count++;
            $payments += count($order['payments']);
            $orderPriceMinor += Money::toMinor($order['orderPrice']);
            $completedMinor += Money::toMinor($order['completedRefunds']);
            $pendingMinor += Money::toMinor($order['pendingReservations']);
            $remainingMinor += Money::toMinor($order['remainingRefundable']);
            $availableMinor += Money::toMinor($order['availableForRefund']);
            $completedCount += count(array_filter(
                $order['refunds'],
                static fn (array $refund): bool => $refund['status'] === OrderRefund::STATUS_COMPLETED
            ));
        }

        return [
            'totalEligibleOrders' => $count,
            'totalSuccessfulPayments' => $payments,
            'totalOrderPrice' => Money::fromMinor($orderPriceMinor),
            'totalCompletedRefundCount' => $completedCount,
            'totalCompletedRefundAmount' => Money::fromMinor($completedMinor),
            'totalPendingRefundAmount' => Money::fromMinor($pendingMinor),
            'totalRemainingRefundable' => Money::fromMinor($remainingMinor),
            'totalAvailableForRefund' => Money::fromMinor($availableMinor),
            // Backward-compatible aliases used by the refund list payload.
            'totalCompletedRefunds' => Money::fromMinor($completedMinor),
            'totalPendingReservations' => Money::fromMinor($pendingMinor),
            'totalOriginalAmount' => Money::fromMinor($orderPriceMinor),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function refundPayload(OrderRefund $refund): array
    {
        $refund->loadMissing([
            'order:id,order_number,customer_name',
            'payment:id,payment_number,payment_reference',
            'creator:id,name',
            'completer:id,name',
        ]);

        $method = (string) $refund->refund_method;
        $reason = (string) $refund->reason;

        return [
            'id' => $refund->id,
            'orderId' => $refund->order_id,
            'paymentId' => $refund->payment_id,
            'refundNumber' => $refund->refund_number,
            'orderNumber' => $refund->order?->order_number,
            'customerName' => $refund->order?->customer_name,
            'paymentNumber' => $refund->payment?->payment_number,
            'paymentReference' => $refund->payment?->payment_reference,
            'refundDate' => $refund->refund_date?->toDateString(),
            'amount' => Money::format($refund->amount),
            'currency' => $refund->currency,
            'refundMethod' => $method,
            'refundMethodLabel' => OrderRefund::METHOD_LABELS[$method] ?? $method,
            'reference' => $refund->reference,
            'reason' => $reason,
            'reasonLabel' => OrderRefund::REASON_LABELS[$reason] ?? $reason,
            'notes' => $refund->notes,
            'status' => $refund->status,
            'statusReason' => $refund->status_reason,
            // UI action eligibility is derived from the model lifecycle so the
            // client never needs to hardcode status IDs or duplicate rules.
            'canCancel' => $refund->status === OrderRefund::STATUS_PENDING,
            'canComplete' => $refund->status === OrderRefund::STATUS_PENDING,
            'isTest' => (bool) $refund->is_test,
            'recordedBy' => $refund->creator?->name,
            'createdBy' => $refund->creator?->name,
            'completedBy' => $refund->completer?->name,
            'createdAt' => $refund->created_at?->toISOString(),
            'completedAt' => $refund->completed_at?->toISOString(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function refundSnapshot(OrderRefund $refund): array
    {
        return $refund->only([
            'id', 'refund_number', 'order_id', 'payment_id', 'refund_date', 'amount',
            'currency', 'refund_method', 'reference', 'reason', 'notes', 'status',
            'status_reason', 'is_test', 'completed_by', 'completed_at',
        ]);
    }

    private function loadRefund(OrderRefund $refund): OrderRefund
    {
        return $refund->loadMissing([
            'order:id,order_number,customer_name',
            'payment:id,payment_number,payment_reference',
            'creator:id,name',
            'completer:id,name',
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function replay(OrderRefund $refund): array
    {
        return [
            'success' => true,
            'replayed' => true,
            'data' => $this->refundPayload($this->loadRefund($refund)),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function changeTo(
        OrderRefund $refund,
        User $actor,
        string $status,
        string $action,
        string $reason
    ): array {
        $reason = trim($reason);
        if ($reason === '') {
            $this->validationFail('A reason is required.', 'reason');
        }

        $updated = DB::transaction(function () use ($refund, $actor, $status, $action, $reason) {
            $locked = OrderRefund::query()->whereKey($refund->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== OrderRefund::STATUS_PENDING) {
                $this->validationFail('Only a pending refund can be '.strtolower($status).'.', 'refund');
            }

            $before = $this->refundSnapshot($locked);
            $locked->update([
                'status' => $status,
                'status_reason' => $reason,
            ]);
            $locked->refresh();

            $this->audit->record(
                $action,
                'order_refund',
                $locked->id,
                $actor,
                $before,
                $this->refundSnapshot($locked),
                $reason
            );

            return $locked;
        });

        return [
            'success' => true,
            'data' => $this->refundPayload($this->loadRefund($updated)),
        ];
    }

    /** Completed and pending refunds both consume the balance. */
    private function reservedMinor(int $paymentId, ?int $excludeRefundId = null): int
    {
        $query = OrderRefund::query()
            ->where('payment_id', $paymentId)
            ->whereIn('status', [OrderRefund::STATUS_COMPLETED, OrderRefund::STATUS_PENDING]);

        if ($excludeRefundId !== null) {
            $query->where('id', '!=', $excludeRefundId);
        }

        return $query->get(['amount'])->sum(static fn (OrderRefund $refund): int => Money::toMinor($refund->amount));
    }

    /**
     * @param  Collection<int, OrderRefund>  $refunds
     */
    private function statusTotalMinor(Collection $refunds, string $status): int
    {
        return $refunds->filter(static fn (OrderRefund $refund): bool => $refund->status === $status)
            ->sum(static fn (OrderRefund $refund): int => Money::toMinor($refund->amount));
    }

    private function isSuccessfulPayment(Payment $payment): bool
    {
        $status = strtoupper(trim((string) $payment->status));
        $paymentStatus = strtoupper(trim((string) $payment->payment_status));

        return $status === Payment::STATUS_PAID || $paymentStatus === Payment::STATUS_PAID;
    }

    private function isCancelledOrder(Order $order): bool
    {
        return strtoupper(trim((string) $order->status)) === Order::STATUS_CANCELLED;
    }

    private function findByIdempotencyKey(string $key): ?OrderRefund
    {
        return OrderRefund::query()->where('idempotency_key', $key)->first();
    }

    /**
     * A hidden per-form token distinguishes retry submissions from genuinely
     * new, otherwise identical requests. The actor is part of the key.
     */
    private function deriveIdempotencyKey(
        int $orderId,
        int $paymentId,
        int $amountMinor,
        string $refundDate,
        string $method,
        ?string $reference,
        string $reason,
        ?string $notes,
        string $currency,
        string $submissionToken,
        User $actor
    ): string {
        $payload = [
            'order_id' => $orderId,
            'payment_id' => $paymentId,
            'amount_minor' => $amountMinor,
            'refund_date' => $refundDate,
            'refund_method' => $method,
            'reference' => $reference,
            'reason' => $reason,
            'notes' => $notes,
            'currency' => $currency,
            'created_by' => (int) $actor->id,
            'submission_token' => $submissionToken,
        ];

        return 'oref-'.hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
    }

    private function nullableString(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }

    private function validationFail(string $message, string $field): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }
}
