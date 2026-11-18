<?php

namespace App\Http\Controllers\Api\Admin\Finance;

use App\Http\Controllers\Controller;
use App\Models\FinanceTransaction;
use App\Services\Finance\FinanceLedgerService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;

class FinanceTransactionController extends Controller
{
    private const CATEGORIES = [
        FinanceTransaction::CATEGORY_REVENUE_RECEIPT,
        FinanceTransaction::CATEGORY_REFUND,
        FinanceTransaction::CATEGORY_CAPITAL_CONTRIBUTION,
        FinanceTransaction::CATEGORY_OPERATING_EXPENSE,
        FinanceTransaction::CATEGORY_PARTNER_REIMBURSEMENT,
        FinanceTransaction::CATEGORY_PARTNER_WITHDRAWAL,
        FinanceTransaction::CATEGORY_PARTNER_LOAN_IN,
        FinanceTransaction::CATEGORY_PARTNER_LOAN_OUT,
        FinanceTransaction::CATEGORY_PARTNER_LOAN_REPAYMENT,
        FinanceTransaction::CATEGORY_PROFIT_DISTRIBUTION,
        FinanceTransaction::CATEGORY_REVERSAL,
        FinanceTransaction::CATEGORY_ADJUSTMENT,
    ];

    public function __construct(private readonly FinanceLedgerService $ledger)
    {
    }

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'account_id' => ['nullable', 'integer', 'exists:finance_accounts,id'],
            'partner_id' => ['nullable', 'integer', 'exists:partners,id'],
            'category' => ['nullable', Rule::in(self::CATEGORIES)],
            'direction' => ['nullable', Rule::in([
                FinanceTransaction::DIRECTION_DEBIT,
                FinanceTransaction::DIRECTION_CREDIT,
            ])],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $query = FinanceTransaction::query()
            ->with([
                'account:id,name,type',
                'partner:id,name',
                'creator:id,name',
                'reversedTransaction:id,transaction_number,category',
            ]);

        if (isset($data['search']) && $data['search'] !== '') {
            $search = trim($data['search']);
            $query->where(function ($q) use ($search) {
                $q->where('transaction_number', 'like', "%{$search}%")
                    ->orWhere('description', 'like', "%{$search}%");
            });
        }

        foreach (['account_id', 'partner_id', 'category', 'direction'] as $field) {
            if (isset($data[$field])) {
                $query->where($field, $data[$field]);
            }
        }

        if (isset($data['from'])) {
            $query->whereDate('transaction_date', '>=', $data['from']);
        }

        if (isset($data['to'])) {
            $query->whereDate('transaction_date', '<=', $data['to']);
        }

        $transactions = $query->orderByDesc('transaction_date')
            ->orderByDesc('id')
            ->paginate((int) ($data['per_page'] ?? 20))
            ->withQueryString();

        return response()->json([
            'success' => true,
            'data' => $transactions->items(),
            'meta' => [
                'currentPage' => $transactions->currentPage(),
                'lastPage' => $transactions->lastPage(),
                'perPage' => $transactions->perPage(),
                'total' => $transactions->total(),
            ],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'account_id' => ['required', 'integer', 'exists:finance_accounts,id'],
            'partner_id' => ['nullable', 'integer', 'exists:partners,id'],
            'category' => ['required', Rule::in(FinanceLedgerService::SUPER_ADMIN_CATEGORIES)],
            'loan_id' => ['nullable', 'integer', 'exists:partner_loans,id'],
            'direction' => ['nullable', Rule::in([
                FinanceTransaction::DIRECTION_DEBIT,
                FinanceTransaction::DIRECTION_CREDIT,
            ])],
            'amount' => ['required', 'regex:/^\d{1,12}(\.\d{1,2})?$/'],
            'transaction_date' => ['required', 'date'],
            'description' => ['required', 'string', 'max:255'],
            'payment_method' => ['nullable', 'string', 'max:40'],
            'idempotency_key' => ['nullable', 'string', 'max:100'],
        ]);

        $user = Auth::user();
        $result = $this->ledger->createTransaction($data, $user, $user->isSuperAdmin());
        $result['transaction']->load([
            'account:id,name,type',
            'partner:id,name',
            'creator:id,name',
        ]);

        return response()->json([
            'success' => true,
            'message' => $result['replayed']
                ? 'Duplicate request ignored; returning the original transaction.'
                : 'Transaction posted.',
            'data' => $result['transaction'],
            'replayed' => $result['replayed'],
        ], $result['replayed'] ? 200 : 201);
    }

    public function show(FinanceTransaction $transaction): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => $transaction->load([
                'account:id,name,type',
                'partner:id,name',
                'creator:id,name',
                'reversedTransaction:id,transaction_number,category',
                'reversals:id,transaction_number,category,amount,direction',
            ]),
        ]);
    }

    public function reverse(Request $request, FinanceTransaction $transaction): JsonResponse
    {
        $data = $request->validate([
            'reason' => ['required', 'string', 'max:500'],
        ]);

        $reversal = $this->ledger->reverseTransaction($transaction, Auth::user(), $data['reason']);
        $reversal->load(['account:id,name', 'partner:id,name', 'creator:id,name']);

        return response()->json([
            'success' => true,
            'message' => 'Transaction reversed.',
            'data' => $reversal,
        ], 201);
    }
}
