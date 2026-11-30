<?php

namespace App\Http\Controllers\Api\Admin\Finance;

use App\Http\Controllers\Controller;
use App\Models\FinanceTransaction;
use App\Services\Finance\FinanceLedgerService;
use App\Services\Finance\FinanceReportService;
use App\Services\Finance\Money;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;

class FinanceTransactionController extends Controller
{
    public function __construct(
        private readonly FinanceLedgerService $ledger,
        private readonly FinanceReportService $reports
    ) {
    }

    /**
     * Consolidated Partner Ledger Report for the existing Transactions page.
     * The separate transaction detail endpoint (show) is intentionally unchanged.
     */
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'partner_id' => ['nullable', 'integer', 'exists:partners,id'],
            'type' => ['nullable', Rule::in(FinanceReportService::LEDGER_TYPES)],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $ledger = $this->reports->partnerLedger($data);

        return response()->json([
            'success' => true,
            'data' => $ledger->items(),
            'meta' => [
                'currentPage' => $ledger->currentPage(),
                'lastPage' => $ledger->lastPage(),
                'perPage' => $ledger->perPage(),
                'total' => $ledger->total(),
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
        $transaction->load([
            'account:id,name,type',
            'partner:id,name',
            'creator:id,name',
            'reversalOf:id,transaction_number,category',
            'reversals:id,transaction_number,category,amount,direction',
        ]);

        $data = $transaction->toArray();

        if ($transaction->journal_group_id !== null) {
            $entries = FinanceTransaction::query()
                ->where('journal_group_id', $transaction->journal_group_id)
                ->orderBy('journal_role')
                ->get([
                    'id', 'transaction_number', 'category', 'direction', 'amount',
                    'transaction_date', 'description', 'journal_role', 'ledger_account',
                    'counter_account', 'source_reference', 'reference_type', 'reference_id',
                    'status', 'is_cash_effect',
                ]);

            $data['journalEntries'] = $entries->map(static fn (FinanceTransaction $entry): array => [
                'id' => $entry->id,
                'transactionNumber' => $entry->transaction_number,
                'role' => $entry->journal_role,
                'transactionType' => $entry->category,
                'direction' => $entry->direction,
                'amount' => Money::format($entry->amount),
                'transactionDate' => $entry->transaction_date?->toDateString(),
                'description' => $entry->description,
                'debitAccount' => $entry->debit_account,
                'creditAccount' => $entry->credit_account,
                'originalReference' => $entry->source_reference,
                'sourceType' => $entry->reference_type,
                'sourceId' => $entry->reference_id,
                'postingStatus' => $entry->status,
                'isCashEffect' => $entry->is_cash_effect,
            ])->all();

            $data['balances'] = [
                'debit' => Money::fromMinor($entries->sum(
                    static fn (FinanceTransaction $entry): int => $entry->journal_role === FinanceTransaction::JOURNAL_DEBIT
                        ? Money::toMinor($entry->amount)
                        : 0
                )),
                'credit' => Money::fromMinor($entries->sum(
                    static fn (FinanceTransaction $entry): int => $entry->journal_role === FinanceTransaction::JOURNAL_CREDIT
                        ? Money::toMinor($entry->amount)
                        : 0
                )),
            ];
        }

        return response()->json([
            'success' => true,
            'data' => $data,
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
