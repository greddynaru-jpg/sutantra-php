<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\OrderResource;
use App\Models\Order;
use App\Models\OrderStatus;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class OrderController extends Controller
{
    /** Status codes are stable master codes; no numeric status IDs are hardcoded. */
    private const STATUS_OUT_FOR_DELIVERY = 'OUT_FOR_DELIVERY';
    private const STATUS_DELIVERED = 'DELIVERED';
    private const STATUS_CANCELLED = 'CANCELLED';

    /**
     * GET /api/orders
     * List orders for the authenticated user.
     */
    public function index(Request $request): JsonResponse
    {
        $orders = Order::query()
            ->where('user_id', $request->user()->id)
            ->with('items')
            ->orderByDesc('created_at')
            ->paginate(20);

        $payload = OrderResource::collection($orders)->response()->getData(true);
        $payload['data'] = array_map(
            fn (array $item): array => $this->withCancellationFlag($item),
            $payload['data']
        );

        return response()->json($payload);
    }

    /**
     * GET /api/orders/{order}
     * Show a specific order belonging to the authenticated user.
     */
    public function show(Request $request, Order $order): JsonResponse
    {
        if ((int) $order->user_id !== (int) $request->user()->id) {
            abort(403, 'Unauthorized');
        }

        $order->load('items');

        return response()->json([
            'data' => $this->withCancellationFlag(
                (new OrderResource($order))->resolve($request)
            ),
        ]);
    }

    /**
     * POST /api/orders/{order}/cancel
     * Customer cancellation. The ownership and status checks are repeated on a
     * locked row so direct API calls and concurrent requests cannot bypass them.
     */
    public function cancel(Request $request, Order $order): JsonResponse
    {
        $user = $request->user();

        $order = DB::transaction(function () use ($order, $user): Order {
            $locked = Order::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();

            if ((int) $locked->user_id !== (int) $user->id) {
                abort(403, 'You are not authorized to cancel this order.');
            }

            $cancelledStatus = OrderStatus::query()
                ->where('code', self::STATUS_CANCELLED)
                ->where('is_active', true)
                ->first();

            if ($cancelledStatus === null) {
                throw ValidationException::withMessages([
                    'order' => ['The cancelled order status is not available.'],
                ]);
            }

            if (! $this->isCancellable($locked, $cancelledStatus)) {
                throw ValidationException::withMessages([
                    'order' => [$this->cancellationBlockedMessage($locked, $cancelledStatus)],
                ]);
            }

            $locked->status = $cancelledStatus->code;
            $locked->save();

            return $locked;
        });

        $order->load('items');

        $data = $this->withCancellationFlag((new OrderResource($order))->resolve($request), false);

        return response()->json([
            'message' => 'Order cancelled successfully.',
            'data' => $data,
        ]);
    }

    /**
     * The customer-facing list/detail payload exposes the server's decision so
     * the UI does not have to duplicate cancellation rules.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function withCancellationFlag(array $data, bool $checkMaster = true): array
    {
        $cancelledStatus = $checkMaster ? $this->activeCancelledStatus() : null;
        $status = (string) ($data['status'] ?? '');
        $data['canCancel'] = $cancelledStatus !== null
            && $this->isCancellableCode($status, (string) $cancelledStatus->code);

        return $data;
    }

    private function activeCancelledStatus(): ?OrderStatus
    {
        return OrderStatus::query()
            ->where('code', self::STATUS_CANCELLED)
            ->where('is_active', true)
            ->first();
    }

    private function isCancellable(Order $order, OrderStatus $cancelledStatus): bool
    {
        return $this->isCancellableCode((string) $order->status, (string) $cancelledStatus->code);
    }

    private function isCancellableCode(string $status, string $cancelledCode): bool
    {
        $current = $this->cancellationStatusKey($status);
        $blocked = array_map(
            static fn (string $code): string => strtoupper($code),
            [
                self::STATUS_OUT_FOR_DELIVERY,
                self::STATUS_DELIVERED,
                self::STATUS_CANCELLED,
                $cancelledCode,
            ]
        );

        return ! in_array($current, $blocked, true);
    }

    /**
     * Legacy SHIPPED orders are the historical equivalent of Out for Delivery.
     */
    private function cancellationStatusKey(string $status): string
    {
        $key = strtoupper(trim($status));

        return $key === 'SHIPPED' ? self::STATUS_OUT_FOR_DELIVERY : $key;
    }

    private function cancellationBlockedMessage(Order $order, OrderStatus $cancelledStatus): string
    {
        $current = $this->cancellationStatusKey((string) $order->status);

        if ($current === strtoupper((string) $cancelledStatus->code) || $current === self::STATUS_CANCELLED) {
            return 'This order has already been cancelled.';
        }

        if ($current === self::STATUS_OUT_FOR_DELIVERY) {
            return 'Orders that are out for delivery cannot be cancelled.';
        }

        if ($current === self::STATUS_DELIVERED) {
            return 'Delivered orders cannot be cancelled.';
        }

        return 'This order can no longer be cancelled.';
    }
}
