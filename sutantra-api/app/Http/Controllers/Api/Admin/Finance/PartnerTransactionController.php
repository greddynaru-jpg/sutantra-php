<?php

namespace App\Http\Controllers\Api\Admin\Finance;

use App\Http\Controllers\Controller;
use App\Models\FinanceAccount;
use App\Models\Partner;
use App\Models\PartnerTransaction;
use App\Models\PartnerTransactionPayment;
use App\Services\Finance\PartnerTransactionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;

/**
 * Centralized Partner Transactions module.
 *
 * Contributions, withdrawals and reimbursements share list/detail/payment
 * endpoints; each workflow has its own write endpoint so its business rules
 * stay explicit. All authority and arithmetic live in PartnerTransactionService.
 */
class PartnerTransactionController extends Controller
{
    private const AMOUNT_RULE = 'regex:/^\d{1,12}(\.\d{1,2})?$/';

    public function __construct(private readonly PartnerTransactionService $service)
    {
    }

    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'type' => ['nullable', Rule::in([
                PartnerTransactionService::TYPE_CONTRIBUTION,
                PartnerTransactionService::TYPE_WITHDRAWAL,
                PartnerTransactionService::TYPE_REIMBURSEMENT,
            ])],
            'partner_id' => ['nullable', 'integer', 'exists:partners,id'],
            'status' => ['nullable', Rule::in([
                PartnerTransactionService::STATUS_PENDING,
                PartnerTransactionService::STATUS_APPROVED,
                PartnerTransactionService::STATUS_REJECTED,
                PartnerTransactionService::STATUS_PARTIALLY_PAID,
                PartnerTransactionService::STATUS_COMPLETED,
            ])],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
            'search' => ['nullable', 'string', 'max:150'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $result = $this->service->index($filters, Auth::user());

        return response()->json([
            'success' => true,
            'data' => [
                'transactions' => collect($result['transactions']->items())
                    ->map(fn (PartnerTransaction $transaction) => $this->service->present($transaction, Auth::user()))
                    ->all(),
                'summary' => $result['summary'],
            ],
            'meta' => [
                'currentPage' => $result['transactions']->currentPage(),
                'lastPage' => $result['transactions']->lastPage(),
                'perPage' => $result['transactions']->perPage(),
                'total' => $result['transactions']->total(),
            ],
        ]);
    }

    public function options(): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => [
                'types' => $this->service->activeTypes()->toArray(),
                'partners' => Partner::query()
                    ->where('status', Partner::STATUS_ACTIVE)
                    ->orderBy('name')
                    ->get(['id', 'name', 'phone'])
                    ->toArray(),
                'accounts' => FinanceAccount::query()
                    ->where('is_active', true)
                    ->orderBy('name')
                    ->get(['id', 'name', 'type'])
                    ->toArray(),
                'paymentMethods' => PartnerTransactionService::PAYMENT_METHODS,
                'statuses' => [
                    PartnerTransactionService::STATUS_PENDING,
                    PartnerTransactionService::STATUS_APPROVED,
                    PartnerTransactionService::STATUS_REJECTED,
                    PartnerTransactionService::STATUS_PARTIALLY_PAID,
                    PartnerTransactionService::STATUS_COMPLETED,
                ],
            ],
        ]);
    }

    public function eligibleExpenses(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'partner_id' => ['nullable', 'integer', 'exists:partners,id'],
            'search' => ['nullable', 'string', 'max:150'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);

        $expenses = $this->service->eligibleExpenses($filters);

        return response()->json([
            'success' => true,
            'data' => $expenses->items(),
            'meta' => [
                'currentPage' => $expenses->currentPage(),
                'lastPage' => $expenses->lastPage(),
                'perPage' => $expenses->perPage(),
                'total' => $expenses->total(),
            ],
        ]);
    }

    public function partnerHistory(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'partner_id' => ['nullable', 'integer', 'exists:partners,id'],
            'type' => ['nullable', Rule::in([
                PartnerTransactionService::TYPE_CONTRIBUTION,
                PartnerTransactionService::TYPE_WITHDRAWAL,
                PartnerTransactionService::TYPE_REIMBURSEMENT,
            ])],
            'status' => ['nullable', Rule::in([
                PartnerTransactionService::STATUS_PENDING,
                PartnerTransactionService::STATUS_APPROVED,
                PartnerTransactionService::STATUS_REJECTED,
                PartnerTransactionService::STATUS_PARTIALLY_PAID,
                PartnerTransactionService::STATUS_COMPLETED,
            ])],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
            'search' => ['nullable', 'string', 'max:150'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $result = $this->service->partnerHistory($filters, Auth::user());

        return response()->json([
            'success' => true,
            'data' => [
                'partners' => $result['partners'],
                'transactions' => collect($result['transactions']->items())
                    ->map(fn (PartnerTransaction $transaction) => $this->service->present($transaction, Auth::user()))
                    ->all(),
                'summary' => $result['summary'],
            ],
            'meta' => [
                'currentPage' => $result['transactions']->currentPage(),
                'lastPage' => $result['transactions']->lastPage(),
                'perPage' => $result['transactions']->perPage(),
                'total' => $result['transactions']->total(),
            ],
        ]);
    }

    public function reimbursementSummary(): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => $this->service->reimbursementSummary(),
        ]);
    }

    public function reimbursementPayments(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'partner_id' => ['nullable', 'integer', 'exists:partners,id'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
            'payment_number' => ['nullable', 'string', 'max:50'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);

        $payments = $this->service->reimbursementPayments($filters);

        return response()->json([
            'success' => true,
            'data' => $payments->items(),
            'meta' => [
                'currentPage' => $payments->currentPage(),
                'lastPage' => $payments->lastPage(),
                'perPage' => $payments->perPage(),
                'total' => $payments->total(),
            ],
        ]);
    }

    public function cancelReimbursementPayment(
        Request $request,
        PartnerTransactionPayment $payment
    ): JsonResponse {
        $data = $request->validate([
            'reason' => ['required', 'string', 'max:1000'],
        ]);

        $cancelled = $this->service->cancelReimbursementPayment($payment, $data['reason'], Auth::user());

        return response()->json([
            'success' => true,
            'message' => 'Reimbursement payment cancelled.',
            'data' => $cancelled,
        ]);
    }

    public function show(PartnerTransaction $transaction): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => $this->service->detail($transaction, Auth::user()),
        ]);
    }

    public function payments(PartnerTransaction $transaction): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => $this->service->payments($transaction),
        ]);
    }

    public function storeContribution(Request $request): JsonResponse
    {
        $data = $this->validateTransaction($request, false);
        $transaction = $this->service->createContribution($data, Auth::user());

        return response()->json([
            'success' => true,
            'message' => 'Partner contribution recorded.',
            'data' => $this->service->detail($transaction, Auth::user()),
        ], 201);
    }

    public function storeWithdrawal(Request $request): JsonResponse
    {
        $data = $this->validateTransaction($request, false);
        $transaction = $this->service->createWithdrawal($data, Auth::user());

        return response()->json([
            'success' => true,
            'message' => 'Partner withdrawal submitted for approval.',
            'data' => $this->service->detail($transaction, Auth::user()),
        ], 201);
    }

    public function storeReimbursement(Request $request): JsonResponse
    {
        $data = $request->validate([
            'partner_id' => ['required', 'integer', 'exists:partners,id'],
            'amount' => ['required', self::AMOUNT_RULE],
            'transaction_date' => ['required', 'date'],
            'payment_date' => ['nullable', 'date'],
            'payment_method' => ['required', Rule::in(PartnerTransactionService::PAYMENT_METHODS)],
            'account_id' => ['required', 'integer', 'exists:finance_accounts,id'],
            'transaction_reference' => ['nullable', 'string', 'max:100'],
            'description' => ['nullable', 'string', 'max:255'],
            'request_id' => ['nullable', 'string', 'max:100'],
        ]);
        $transaction = $this->service->createReimbursement($data, Auth::user());

        return response()->json([
            'success' => true,
            'message' => 'Partner reimbursement recorded.',
            'data' => $this->service->detail($transaction, Auth::user()),
        ], 201);
    }

    public function approve(Request $request, PartnerTransaction $transaction): JsonResponse
    {
        $data = $request->validate([
            'comment' => ['nullable', 'string', 'max:1000'],
        ]);
        $transaction = $this->service->approve($transaction, Auth::user(), $data['comment'] ?? null);

        return response()->json([
            'success' => true,
            'message' => 'Partner withdrawal approved.',
            'data' => $this->service->detail($transaction, Auth::user()),
        ]);
    }

    public function reject(Request $request, PartnerTransaction $transaction): JsonResponse
    {
        $data = $request->validate([
            'reason' => ['required', 'string', 'max:1000'],
        ]);
        $transaction = $this->service->reject($transaction, Auth::user(), $data['reason']);

        return response()->json([
            'success' => true,
            'message' => 'Partner withdrawal rejected.',
            'data' => $this->service->detail($transaction, Auth::user()),
        ]);
    }

    public function storePayment(Request $request, PartnerTransaction $transaction): JsonResponse
    {
        $data = $request->validate([
            'amount' => ['required', self::AMOUNT_RULE],
            'payment_date' => ['nullable', 'date'],
            'payment_method' => ['required', Rule::in(PartnerTransactionService::PAYMENT_METHODS)],
            'account_id' => ['required', 'integer', 'exists:finance_accounts,id'],
            'transaction_reference' => ['nullable', 'string', 'max:100'],
        ]);

        $payment = $this->service->recordPayment($transaction, $data, Auth::user());

        return response()->json([
            'success' => true,
            'message' => 'Payment recorded.',
            'data' => [
                'payment' => $payment,
                'transaction' => $this->service->detail($transaction->refresh(), Auth::user()),
            ],
        ], 201);
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    private function transactionRules(bool $requireExpense): array
    {
        return [
            'partner_id' => ['required', 'integer', 'exists:partners,id'],
            'amount' => ['required', self::AMOUNT_RULE],
            'transaction_date' => ['nullable', 'date'],
            'description' => ['nullable', 'string', 'max:255'],
            'payment_amount' => ['nullable', self::AMOUNT_RULE],
            'payment_date' => ['nullable', 'date'],
            'payment_method' => ['nullable', Rule::in(PartnerTransactionService::PAYMENT_METHODS)],
            'account_id' => ['nullable', 'integer', 'exists:finance_accounts,id'],
            'transaction_reference' => ['nullable', 'string', 'max:100'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function validateTransaction(Request $request, bool $requireExpense): array
    {
        return $request->validate($this->transactionRules($requireExpense));
    }
}
