<?php

namespace App\Services\Finance;

use App\Models\ExpensePayment;
use App\Models\FinanceAccount;
use App\Models\FinanceTransaction;
use App\Models\Partner;
use App\Models\PartnerExpense;
use App\Models\Scopes\ExcludeTestFinanceTransactions;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Expense Payments module.
 *
 * Expense identity, approval and amount remain owned by the Expenses module.
 * This service only reads those fields and records/validates rows in the
 * existing expense_payments table. Posting reuses the existing ledger service
 * and the same settlement category as the original payment workflow.
 */
final class ExpensePaymentService
{
    public const PAYMENT_STATUS_UNPAID = 'UNPAID';
    public const PAYMENT_STATUS_PARTIAL = 'PARTIAL';
    public const PAYMENT_STATUS_PAID = 'PAID';

    public function __construct(
        private readonly FinanceLedgerService $ledger,
        private readonly FinanceAuditService $audit,
        private readonly PartnerExpenseApprovalService $approval
    ) {
    }

    /** @var array<int, Partner|null> */
    private array $submitterPartnerCache = [];

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function index(array $filters): array
    {
        $paidExpression = $this->paidExpression();

        $query = PartnerExpense::query()
            ->select('expenses.*')
            ->selectRaw($paidExpression.' as ep_paid_amount')
            ->selectRaw('greatest(expenses.amount - ('.$paidExpression.'), 0) as ep_outstanding_amount')
            ->with([
                'partner:id,name,status',
                'category:id,name,expense_type',
            ]);

        $this->applyEligibility($query);
        $this->applyFilters($query, $filters, $paidExpression);

        $summaryQuery = clone $query;
        $paginator = $query->orderByDesc('expense_date')
            ->orderByDesc('id')
            ->paginate(max(1, min(100, (int) ($filters['per_page'] ?? 20))))
            ->withQueryString();

        return [
            'success' => true,
            'data' => $paginator->through(fn (PartnerExpense $expense): array => $this->expensePayload($expense))->items(),
            'meta' => [
                'currentPage' => $paginator->currentPage(),
                'lastPage' => $paginator->lastPage(),
                'perPage' => $paginator->perPage(),
                'total' => $paginator->total(),
            ],
            'summary' => $this->summarize($summaryQuery->get()),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function show(int $expenseId): array
    {
        $expense = PartnerExpense::query()
            ->with([
                'partner:id,name,status',
                'category:id,name,expense_type',
            ])
            ->findOrFail($expenseId);

        if (! $this->isEligible($expense)) {
            $this->fail('Only an approved expense is available for payment.', 'expense');
        }

        return [
            'success' => true,
            'data' => $this->expensePayload($expense, true),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function store(array $data, User $actor): array
    {
        $expenseId = (int) ($data['expense_id'] ?? 0);
        $amountMinor = Money::toMinor($data['amount'] ?? 0);
        $paidBy = strtoupper(trim((string) ($data['paid_by'] ?? '')));
        $paymentDate = (string) ($data['payment_date'] ?? IndianFormat::todayIso());
        $accountId = (int) ($data['account_id'] ?? 0);
        $partnerId = (int) ($data['partner_id'] ?? 0);
        $explicitIdempotencyKey = $this->nullableString($data['idempotency_key'] ?? null);
        $submissionToken = $this->nullableString($data['submission_token'] ?? null) ?? '';

        if ($amountMinor <= 0) {
            $this->fail('Payment amount must be greater than zero.', 'amount');
        }
        if (! in_array($paidBy, [ExpensePayment::PAID_BY_BUSINESS, ExpensePayment::PAID_BY_PARTNER], true)) {
            $this->fail('A valid payer is required (BUSINESS or PARTNER).', 'paid_by');
        }
        $expense = PartnerExpense::query()->find($expenseId);
        if ($expense === null) {
            $this->fail('The expense does not exist.', 'expense_id');
        }

        // The payer kind is derived from the expense submitter, resolved from
        // expenses.created_by. The logged-in user is irrelevant here. The
        // partner identity itself always comes from expenses.partner_id below.
        $submitterPartner = $this->submittingPartner($expense);
        $isPartnerSubmitted = $submitterPartner !== null;

        if ($isPartnerSubmitted && $paidBy === ExpensePayment::PAID_BY_BUSINESS) {
            $this->fail(
                'A partner-submitted expense can only be paid by its submitting partner.',
                'paid_by'
            );
        }
        if (! $isPartnerSubmitted && $paidBy === ExpensePayment::PAID_BY_PARTNER) {
            $this->fail(
                'This expense was not submitted by a partner. Partner payment is not available.',
                'paid_by'
            );
        }

        if ($paidBy === ExpensePayment::PAID_BY_BUSINESS) {
            if ($accountId <= 0) {
                $this->fail('A business account is required for a business payment.', 'account_id');
            }
            if (FinanceAccount::query()->whereKey($accountId)->where('is_active', true)->doesntExist()) {
                $this->fail('The selected account does not exist or is inactive.', 'account_id');
            }
        } else {
            // Partner-funded payments store only the partner. The ledger account
            // needed for posting is resolved from the expense's own funding source.
            $accountId = 0;
            $originalPartnerId = (int) ($expense->partner_id ?? 0);
            if ($originalPartnerId <= 0) {
                $this->fail('This expense has no partner available for a partner payment.', 'partner_id');
            }
            if ($partnerId <= 0) {
                $this->fail('A partner is required when the payment is made by a partner.', 'partner_id');
            }
            if ($partnerId !== $originalPartnerId) {
                $this->fail(
                    'Only the partner associated with this expense can fund a partner payment.',
                    'partner_id'
                );
            }
            if (Partner::query()->whereKey($originalPartnerId)->where('status', Partner::STATUS_ACTIVE)->doesntExist()) {
                $this->fail('The partner associated with this expense does not exist or is inactive.', 'partner_id');
            }

            // Persist the expense's original partner rather than trusting the
            // request or deriving it from the authenticated user.
            $partnerId = $originalPartnerId;
        }

        // The GUI never exposes a key. Derive one from the normalized request plus
        // the hidden per-form submission token, so a retry replays safely while a
        // new, otherwise identical, payment gets its own key.
        $idempotencyKey = $explicitIdempotencyKey ?? $this->deriveIdempotencyKey(
            $expenseId,
            $amountMinor,
            $paidBy,
            $paymentDate,
            $accountId,
            $partnerId,
            $submissionToken,
            $data,
            $actor
        );

        if ($idempotencyKey !== null) {
            $existing = $this->findByIdempotencyKey($expenseId, $idempotencyKey);
            if ($existing !== null) {
                return [
                    'success' => true,
                    'replayed' => true,
                    'data' => $this->paymentPayload($this->loadPayment($existing)),
                ];
            }
        }

        try {
            $payment = DB::transaction(function () use (
                $expenseId,
                $amountMinor,
                $paidBy,
                $paymentDate,
                $accountId,
                $partnerId,
                $data,
                $idempotencyKey,
                $actor
            ) {
                $expense = PartnerExpense::query()->whereKey($expenseId)->lockForUpdate()->firstOrFail();

                if (! $this->isEligible($expense)) {
                    $this->fail('Only an approved expense is available for payment.', 'expense');
                }

                if ($idempotencyKey !== null) {
                    $existing = $this->findByIdempotencyKey($expense->id, $idempotencyKey);
                    if ($existing !== null) {
                        return $existing;
                    }
                }

                $outstandingMinor = max(0, Money::toMinor($expense->amount) - $this->paidTotalMinor($expense->id));
                if ($amountMinor > $outstandingMinor) {
                    $this->fail('Payment amount cannot exceed the outstanding amount.', 'amount');
                }
                if ($outstandingMinor <= 0) {
                    $this->fail('This expense has no outstanding amount.', 'expense');
                }

                // The existing settlement posting requires a partner on this
                // category. Business-paid expenses still settle the partner
                // payable recorded when the expense was approved.
                $postingPartnerId = $paidBy === ExpensePayment::PAID_BY_PARTNER
                    ? $partnerId
                    : (int) $expense->partner_id;
                if ($postingPartnerId <= 0) {
                    $this->fail('This expense has no partner available for the payment posting.', 'partner_id');
                }

                $postingAccountId = $paidBy === ExpensePayment::PAID_BY_BUSINESS
                    ? $accountId
                    : $this->resolvePostingAccountId($expense);

                $payment = ExpensePayment::create([
                    'expense_id' => $expense->id,
                    'payment_date' => $paymentDate,
                    'amount' => Money::fromMinor($amountMinor),
                    'payment_method' => strtoupper(trim((string) ($data['payment_method'] ?? ''))),
                    'transaction_reference' => $this->nullableString($data['transaction_reference'] ?? null),
                    'paid_by' => $paidBy,
                    'partner_id' => $paidBy === ExpensePayment::PAID_BY_PARTNER ? $partnerId : null,
                    'account_id' => $paidBy === ExpensePayment::PAID_BY_BUSINESS ? $accountId : null,
                    'status' => ExpensePayment::STATUS_APPROVED,
                    'created_by' => $actor->id,
                    'approved_by' => $actor->id,
                    'approved_at' => now(),
                    'posting_status' => ExpensePayment::POSTING_PENDING,
                    'notes' => $this->nullableString($data['notes'] ?? null),
                    'idempotency_key' => $idempotencyKey,
                    'is_test' => (bool) $expense->is_test,
                ]);

                $result = $this->ledger->createTransaction([
                    'account_id' => $postingAccountId,
                    'partner_id' => $postingPartnerId,
                    'category' => FinanceTransaction::CATEGORY_PARTNER_EXPENSE_SETTLEMENT,
                    'amount' => Money::fromMinor($amountMinor),
                    'transaction_date' => $paymentDate,
                    'description' => substr('Expense payment for #'.$expense->expense_number.': '.$expense->description, 0, 255),
                    'reference_type' => ExpensePayment::class,
                    'reference_id' => $payment->id,
                    'idempotency_key' => 'expense-payment:'.$payment->id,
                    'is_test' => (bool) $expense->is_test,
                ], $actor, $actor->isSuperAdmin());

                $payment->update([
                    'finance_transaction_id' => $result['transaction']->id,
                    'posting_status' => ExpensePayment::POSTING_POSTED,
                    'posting_error' => null,
                ]);

                $this->audit->record(
                    'EXPENSE_PAYMENT_RECORDED',
                    'expense_payment',
                    $payment->id,
                    $actor,
                    null,
                    $this->paymentSnapshot($payment->fresh())
                );

                return $payment;
            });
        } catch (UniqueConstraintViolationException $exception) {
            if ($idempotencyKey !== null) {
                $existing = $this->findByIdempotencyKey($expenseId, $idempotencyKey);
                if ($existing !== null) {
                    return [
                        'success' => true,
                        'replayed' => true,
                        'data' => $this->paymentPayload($this->loadPayment($existing)),
                    ];
                }
            }

            throw $exception;
        }

        return [
            'success' => true,
            'replayed' => false,
            'data' => $this->paymentPayload($this->loadPayment($payment)),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function reverse(int $paymentId, User $actor, string $reason): array
    {
        $reason = trim($reason);
        if ($reason === '') {
            $this->fail('A reversal reason is required.', 'reason');
        }

        $payment = DB::transaction(function () use ($paymentId, $actor, $reason) {
            $payment = ExpensePayment::query()->whereKey($paymentId)->lockForUpdate()->firstOrFail();

            if ($payment->reversal_transaction_id !== null) {
                $this->fail('This payment has already been reversed.', 'payment');
            }
            if ($payment->finance_transaction_id === null) {
                $this->fail('This payment has no posted financial transaction to reverse.', 'payment');
            }

            $transaction = FinanceTransaction::withoutGlobalScope(ExcludeTestFinanceTransactions::class)
                ->find($payment->finance_transaction_id);
            if ($transaction === null) {
                $this->fail('The linked financial transaction could not be found.', 'payment');
            }

            $before = $this->paymentSnapshot($payment);
            $reversal = $this->ledger->reverseTransaction($transaction, $actor, $reason);

            $payment->update([
                'status' => ExpensePayment::STATUS_REJECTED,
                'reversal_transaction_id' => $reversal->id,
                'posting_status' => ExpensePayment::POSTING_REVERSED,
                'notes' => $this->appendNote($payment->notes, 'Reversal: '.$reason),
            ]);

            $this->audit->record(
                'EXPENSE_PAYMENT_REVERSED',
                'expense_payment',
                $payment->id,
                $actor,
                $before,
                $this->paymentSnapshot($payment->fresh()),
                $reason
            );

            return $payment;
        });

        return [
            'success' => true,
            'data' => $this->paymentPayload($this->loadPayment($payment)),
        ];
    }

    private function applyEligibility($query): void
    {
        $query->where(static function ($query): void {
            $query->whereIn('expenses.status', PartnerExpense::RECOGNIZED_STATUSES)
                ->orWhereExists(static function ($subQuery): void {
                    $subQuery->select(DB::raw(1))
                        ->from('expense_payments as ep')
                        ->whereColumn('ep.expense_id', 'expenses.id')
                        ->where('ep.status', ExpensePayment::STATUS_APPROVED)
                        ->whereNull('ep.reversal_transaction_id')
                        ->where('ep.amount', '>', 0);
                });
        })->whereNotIn('expenses.status', [
            PartnerExpense::STATUS_REJECTED,
            PartnerExpense::STATUS_CANCELLED,
            PartnerExpense::STATUS_REVERSED,
        ]);
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    private function applyFilters($query, array $filters, string $paidExpression): void
    {
        if (! empty($filters['partner_id'])) {
            $query->where('expenses.partner_id', (int) $filters['partner_id']);
        }

        if (! empty($filters['expense_type'])) {
            $query->where('expenses.expense_type', strtolower(trim((string) $filters['expense_type'])));
        }

        if (! empty($filters['from'])) {
            $query->whereDate('expenses.expense_date', '>=', $filters['from']);
        }
        if (! empty($filters['to'])) {
            $query->whereDate('expenses.expense_date', '<=', $filters['to']);
        }

        if (! empty($filters['payment_status'])) {
            $status = strtoupper(trim((string) $filters['payment_status']));
            match ($status) {
                self::PAYMENT_STATUS_UNPAID => $query->whereRaw($paidExpression.' = 0'),
                self::PAYMENT_STATUS_PARTIAL => $query->whereRaw($paidExpression.' > 0')
                    ->whereRaw($paidExpression.' < expenses.amount'),
                self::PAYMENT_STATUS_PAID => $query->whereRaw($paidExpression.' >= expenses.amount'),
                default => null,
            };
        }

        if (! empty($filters['search'])) {
            $term = '%'.trim((string) $filters['search']).'%';
            $query->where(static function ($query) use ($term): void {
                $query->where('expenses.expense_number', 'like', $term)
                    ->orWhere('expenses.description', 'like', $term)
                    ->orWhere('expenses.reference', 'like', $term)
                    ->orWhere('expenses.vendor_name', 'like', $term);
            });
        }
    }

    private function paidExpression(): string
    {
        return "(select coalesce(sum(ep.amount), 0) from expense_payments ep "
            ."where ep.expense_id = expenses.id and ep.status = 'APPROVED' "
            .'and ep.reversal_transaction_id is null and ep.amount > 0)';
    }

    /**
     * @param  iterable<PartnerExpense>  $expenses
     * @return array<string, mixed>
     */
    private function summarize(iterable $expenses): array
    {
        $totalPaid = 0;
        $totalOutstanding = 0;
        $unpaid = 0;
        $partial = 0;
        $count = 0;

        foreach ($expenses as $expense) {
            $count++;
            $amountMinor = Money::toMinor($expense->amount);
            $paidMinor = Money::toMinor($expense->getAttribute('ep_paid_amount'));
            $outstandingMinor = max(0, $amountMinor - $paidMinor);

            $totalPaid += $paidMinor;
            $totalOutstanding += $outstandingMinor;

            if ($paidMinor <= 0) {
                $unpaid++;
            } elseif ($paidMinor < $amountMinor) {
                $partial++;
            }
        }

        return [
            'totalApprovedExpenses' => $count,
            'totalPaid' => Money::fromMinor($totalPaid),
            'totalOutstanding' => Money::fromMinor($totalOutstanding),
            'unpaidExpenses' => $unpaid,
            'partiallyPaidExpenses' => $partial,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function expensePayload(PartnerExpense $expense, bool $includePayments = false): array
    {
        $hasAggregate = array_key_exists('ep_paid_amount', $expense->getAttributes());

        if ($hasAggregate && ! $includePayments) {
            $paidMinor = Money::toMinor($expense->getAttribute('ep_paid_amount'));
            $payments = collect();
        } else {
            $payments = ExpensePayment::query()
                ->where('expense_id', $expense->id)
                ->with([
                    'partner:id,name',
                    'account:id,name',
                    'creator:id,name',
                    'approver:id,name',
                    'transaction:id,transaction_number',
                    'reversalTransaction:id,transaction_number',
                ])
                ->orderByDesc('payment_date')
                ->orderByDesc('id')
                ->get();

            $paidMinor = $payments->filter(static fn (ExpensePayment $payment): bool => $payment->isValidApproved())
                ->sum(static fn (ExpensePayment $payment): int => Money::toMinor($payment->amount));
        }

        $amountMinor = Money::toMinor($expense->amount);
        $submitterPartner = $this->submittingPartner($expense);

        return [
            'id' => $expense->id,
            'expenseNumber' => $expense->expense_number,
            'expenseType' => strtoupper((string) $expense->expense_type),
            'expenseTypeId' => $expense->expense_type,
            'categoryId' => $expense->category_id,
            'category' => $expense->category?->name ?? $expense->expense_category,
            'partnerId' => $expense->partner_id,
            'partnerName' => $expense->partner?->name,
            // The recorder identity (expenses.created_by), exposed separately
            // for audit/display. It is NOT the PARTNER payer; the payer is
            // always expenses.partner_id above.
            'submitterPartnerId' => $submitterPartner?->id,
            'submitterPartnerName' => $submitterPartner?->name,
            'isPartnerSubmitted' => $submitterPartner !== null,
            'expenseDate' => $expense->expense_date?->toDateString(),
            'description' => $expense->description,
            'vendorName' => $expense->vendor_name,
            'reference' => $expense->reference,
            'approvalStatus' => (string) ($expense->getRawOriginal('status') ?: $expense->status),
            'postingStatus' => $expense->posting_status,
            'approvedAmount' => Money::fromMinor($amountMinor),
            'amountPaid' => Money::fromMinor($paidMinor),
            'outstandingAmount' => Money::fromMinor(max(0, $amountMinor - $paidMinor)),
            'paymentStatus' => $this->paymentStatus($amountMinor, $paidMinor),
            'paymentProgress' => $amountMinor > 0
                ? (int) min(100, (int) round(($paidMinor / $amountMinor) * 100))
                : ($paidMinor > 0 ? 100 : 0),
            'isTest' => (bool) $expense->is_test,
            'payments' => $includePayments
                ? $payments->map(fn (ExpensePayment $payment): array => $this->paymentPayload($payment))->values()->all()
                : [],
        ];
    }

    /**
     * Resolve the partner that submitted an expense from expenses.created_by.
     *
     * partners.user_id is the explicit user-partner relationship and is unique.
     * Where that legacy link is absent, reuse the normalized-phone identity
     * that was authoritative when the expense was created and approved. Never
     * guess from user ID equality or the currently logged-in user.
     */
    private function submittingPartner(PartnerExpense $expense): ?Partner
    {
        $userId = (int) ($expense->created_by ?? 0);
        if ($userId <= 0) {
            return null;
        }
        if (array_key_exists($userId, $this->submitterPartnerCache)) {
            return $this->submitterPartnerCache[$userId];
        }

        $submitter = User::query()->find($userId);
        if ($submitter === null) {
            return $this->submitterPartnerCache[$userId] = null;
        }

        $linked = Partner::query()
            ->where('user_id', $submitter->id)
            ->where('status', Partner::STATUS_ACTIVE)
            ->get();

        $partner = $linked->count() === 1
            ? $linked->first()
            : $this->approval->linkedActivePartner($submitter);

        return $this->submitterPartnerCache[$userId] = $partner;
    }

    /**
     * @return array<string, mixed>
     */
    private function paymentPayload(ExpensePayment $payment): array
    {
        return [
            'id' => $payment->id,
            'expenseId' => $payment->expense_id,
            'paymentNumber' => $payment->payment_number,
            'paymentDate' => $payment->payment_date?->toDateString(),
            'amount' => Money::format($payment->amount),
            'paymentMethod' => $payment->payment_method,
            'transactionReference' => $payment->transaction_reference,
            'paidBy' => $payment->paid_by,
            'partnerId' => $payment->partner_id,
            'partnerName' => $payment->partner?->name,
            'accountId' => $payment->account_id,
            'accountName' => $payment->account?->name,
            'status' => $payment->status,
            'approvalStatus' => $payment->status,
            'postingStatus' => $payment->posting_status,
            'financeTransactionId' => $payment->finance_transaction_id,
            'financeTransactionNumber' => $payment->transaction?->transaction_number,
            'reversalTransactionId' => $payment->reversal_transaction_id,
            'reversalTransactionNumber' => $payment->reversalTransaction?->transaction_number,
            'notes' => $payment->notes,
            'isTest' => (bool) $payment->is_test,
            'createdBy' => $payment->creator?->name,
            'approvedBy' => $payment->approver?->name,
            'createdAt' => $payment->created_at?->toISOString(),
            'updatedAt' => $payment->updated_at?->toISOString(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function paymentSnapshot(ExpensePayment $payment): array
    {
        return [
            'id' => $payment->id,
            'expenseId' => $payment->expense_id,
            'paymentNumber' => $payment->payment_number,
            'amount' => Money::format($payment->amount),
            'paymentDate' => $payment->payment_date?->toDateString(),
            'paymentMethod' => $payment->payment_method,
            'transactionReference' => $payment->transaction_reference,
            'paidBy' => $payment->paid_by,
            'partnerId' => $payment->partner_id,
            'accountId' => $payment->account_id,
            'status' => $payment->status,
            'postingStatus' => $payment->posting_status,
            'financeTransactionId' => $payment->finance_transaction_id,
            'reversalTransactionId' => $payment->reversal_transaction_id,
            'notes' => $payment->notes,
        ];
    }

    private function loadPayment(ExpensePayment $payment): ExpensePayment
    {
        return $payment->loadMissing([
            'partner:id,name',
            'account:id,name',
            'creator:id,name',
            'approver:id,name',
            'transaction:id,transaction_number',
            'reversalTransaction:id,transaction_number',
        ]);
    }

    private function findByIdempotencyKey(int $expenseId, string $key): ?ExpensePayment
    {
        return ExpensePayment::query()
            ->where('expense_id', $expenseId)
            ->where('idempotency_key', $key)
            ->first();
    }

    /**
     * Build a stable key from the canonical request fields plus the hidden
     * submission token. Retries of one form submission resolve to the same key;
     * a new submission with identical visible fields gets a different key.
     */
    private function deriveIdempotencyKey(
        int $expenseId,
        int $amountMinor,
        string $paidBy,
        string $paymentDate,
        int $accountId,
        int $partnerId,
        string $submissionToken,
        array $data,
        User $actor
    ): string {
        $payload = [
            'expense_id' => $expenseId,
            'amount_minor' => $amountMinor,
            'payment_date' => $paymentDate,
            'payment_method' => strtoupper(trim((string) ($data['payment_method'] ?? ''))),
            'transaction_reference' => $this->nullableString($data['transaction_reference'] ?? null),
            'paid_by' => $paidBy,
            'partner_id' => $paidBy === ExpensePayment::PAID_BY_PARTNER ? $partnerId : null,
            'account_id' => $paidBy === ExpensePayment::PAID_BY_BUSINESS ? $accountId : null,
            'notes' => $this->nullableString($data['notes'] ?? null),
            'created_by' => (int) $actor->id,
            'submission_token' => $submissionToken,
        ];

        return 'epay-'.hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
    }

    private function paidTotalMinor(int $expenseId): int
    {
        return Money::toMinor(
            ExpensePayment::query()->valid()
                ->where('expense_id', $expenseId)
                ->sum('expense_payments.amount')
        );
    }

    /**
     * PARTNER payments do not store a business account on the payment row, but
     * the existing ledger still requires one. Reuse the expense's own active
     * funding account (read-only from the Expenses/Accounts sources), falling
     * back deterministically to the first active account.
     */
    private function resolvePostingAccountId(PartnerExpense $expense): int
    {
        $account = $expense->account;

        if ($account !== null && $account->is_active) {
            return (int) $account->id;
        }

        $fallbackId = (int) FinanceAccount::query()
            ->where('is_active', true)
            ->orderBy('id')
            ->value('id');

        if ($fallbackId <= 0) {
            $this->fail('An active business account is required for the payment posting.', 'account_id');
        }

        return $fallbackId;
    }

    private function isEligible(PartnerExpense $expense): bool
    {
        if (in_array($expense->status, [
            PartnerExpense::STATUS_REJECTED,
            PartnerExpense::STATUS_CANCELLED,
            PartnerExpense::STATUS_REVERSED,
        ], true)) {
            return false;
        }

        return in_array($expense->status, PartnerExpense::RECOGNIZED_STATUSES, true)
            || ExpensePayment::query()->valid()->where('expense_id', $expense->id)->exists();
    }

    private function paymentStatus(int $amountMinor, int $paidMinor): string
    {
        if ($amountMinor <= 0 || $paidMinor >= $amountMinor) {
            return self::PAYMENT_STATUS_PAID;
        }

        return $paidMinor > 0 ? self::PAYMENT_STATUS_PARTIAL : self::PAYMENT_STATUS_UNPAID;
    }

    private function appendNote(?string $notes, string $addition): string
    {
        $notes = trim((string) $notes);

        return $notes === '' ? $addition : $notes."\n".$addition;
    }

    private function nullableString(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }

    private function fail(string $message, string $field): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }
}
