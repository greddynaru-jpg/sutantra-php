<?php

namespace App\Http\Controllers\Api\Admin\Finance;

use App\Http\Controllers\Controller;
use App\Models\ExpensePayment;
use App\Models\PartnerExpense;
use App\Services\Finance\ExpensePaymentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;

class ExpensePaymentController extends Controller
{
    public function __construct(private readonly ExpensePaymentService $payments)
    {
    }

    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:255'],
            'partner_id' => ['nullable', 'integer', 'exists:partners,id'],
            'expense_type' => ['nullable', 'string', 'max:20'],
            'payment_status' => ['nullable', 'string', Rule::in(['UNPAID', 'PARTIAL', 'PAID'])],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        return response()->json($this->payments->index($filters));
    }

    public function show(PartnerExpense $expense): JsonResponse
    {
        return response()->json($this->payments->show($expense->id));
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'expense_id' => ['required', 'integer', 'exists:expenses,id'],
            'payment_date' => ['nullable', 'date'],
            'amount' => ['required', 'regex:/^\d{1,12}(\.\d{1,2})?$/'],
            'payment_method' => ['required', 'string', Rule::in(ExpensePayment::PAYMENT_METHODS)],
            'transaction_reference' => ['nullable', 'string', 'max:100'],
            'paid_by' => ['required', 'string', Rule::in([
                ExpensePayment::PAID_BY_BUSINESS,
                ExpensePayment::PAID_BY_PARTNER,
            ])],
            'partner_id' => [
                'nullable',
                'integer',
                'exclude_if:paid_by,BUSINESS',
                'required_if:paid_by,PARTNER',
                'exists:partners,id',
            ],
            'account_id' => [
                'nullable',
                'integer',
                'exclude_if:paid_by,PARTNER',
                'required_if:paid_by,BUSINESS',
                'exists:finance_accounts,id',
            ],
            'notes' => ['nullable', 'string', 'max:2000'],
            'idempotency_key' => ['nullable', 'string', 'max:100'],
            'submission_token' => ['nullable', 'string', 'max:100'],
        ]);

        $result = $this->payments->store($data, Auth::user());

        return response()->json($result, $result['replayed'] ? 200 : 201);
    }

    public function reverse(Request $request, ExpensePayment $payment): JsonResponse
    {
        $data = $request->validate([
            'reason' => ['required', 'string', 'max:500'],
        ]);

        return response()->json($this->payments->reverse($payment->id, Auth::user(), $data['reason']));
    }
}
