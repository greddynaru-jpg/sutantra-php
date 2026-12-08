<?php

namespace App\Http\Controllers\Api\Admin\Finance;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\OrderRefund;
use App\Services\Finance\OrderRefundService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;

class OrderRefundController extends Controller
{
    public function __construct(private readonly OrderRefundService $refunds)
    {
    }

    /**
     * Refunds recorded against customer payments.
     */
    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:255'],
            'customer' => ['nullable', 'string', 'max:255'],
            'status' => ['nullable', 'string', Rule::in(OrderRefund::STATUSES)],
            'refund_status' => ['nullable', 'string', Rule::in([
                ...OrderRefund::STATUSES,
                'PARTIALLY_REFUNDED',
                'NOT_REFUNDED',
            ])],
            'refund_method' => ['nullable', 'string', Rule::in(OrderRefund::METHODS)],
            'reason' => ['nullable', 'string', Rule::in(OrderRefund::REASONS)],
            'order_id' => ['nullable', 'integer', 'exists:orders,id'],
            'payment_id' => ['nullable', 'integer', 'exists:payments,id'],
            'order_from' => ['nullable', 'date_format:Y-m-d'],
            'order_to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:order_from'],
            'refund_from' => ['nullable', 'date_format:Y-m-d'],
            'refund_to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:refund_from'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        return response()->json($this->refunds->index($filters));
    }

    /**
     * Orders with successful payments and a refundable balance.
     */
    public function eligibleOrders(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:255'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        return response()->json($this->refunds->eligibleOrders($filters));
    }

    public function eligibleOrder(Order $order): JsonResponse
    {
        return response()->json($this->refunds->eligibleOrderDetail($order->id));
    }

    public function show(OrderRefund $refund): JsonResponse
    {
        return response()->json($this->refunds->show($refund));
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'order_id' => ['required', 'integer', 'exists:orders,id'],
            'payment_id' => ['required', 'integer', 'exists:payments,id'],
            'refund_date' => ['required', 'date_format:Y-m-d'],
            'amount' => ['required', 'regex:/^\d{1,12}(\.\d{1,2})?$/'],
            'refund_method' => ['required', 'string', Rule::in(OrderRefund::METHODS)],
            'reference' => [
                'nullable',
                'string',
                'max:100',
                'required_if:refund_method,BANK_TRANSFER',
            ],
            'reason' => ['required', 'string', Rule::in(OrderRefund::REASONS)],
            'notes' => ['nullable', 'string', 'max:2000'],
            'submission_token' => ['nullable', 'string', 'max:100'],
            'idempotency_key' => ['nullable', 'string', 'max:100'],
        ]);

        $result = $this->refunds->store($data, Auth::user());

        return response()->json($result, $result['replayed'] ? 200 : 201);
    }

    public function complete(OrderRefund $refund): JsonResponse
    {
        return response()->json($this->refunds->complete($refund, Auth::user()));
    }

    public function fail(Request $request, OrderRefund $refund): JsonResponse
    {
        $data = $request->validate([
            'reason' => ['required', 'string', 'max:500'],
        ]);

        return response()->json($this->refunds->fail($refund, Auth::user(), $data['reason']));
    }

    public function cancel(Request $request, OrderRefund $refund): JsonResponse
    {
        $data = $request->validate([
            'reason' => ['required', 'string', 'max:500'],
        ]);

        return response()->json($this->refunds->cancel($refund, Auth::user(), $data['reason']));
    }
}
