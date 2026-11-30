<?php

namespace App\Http\Controllers\Api\Admin\Finance;

use App\Http\Controllers\Controller;
use App\Models\FinanceAccount;
use App\Models\FinanceTransaction;
use App\Models\ProfitShareRule;
use App\Services\Finance\FinanceLedgerService;
use App\Services\Finance\Money;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Read-only finance overview. All figures are derived from authoritative
 * records: paid orders for revenue, the finance ledger for cash movements and
 * partner_loans for principal. No figure is hardcoded.
 */
class FinanceOverviewController extends Controller
{
    public function __construct(private readonly FinanceLedgerService $ledger)
    {
    }

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
        ]);

        $from = $data['from'] ?? null;
        $to = $data['to'] ?? null;
        $totals = $this->ledger->categoryTotalsMinor($from, $to);

        $netInflow = function (string $category) use ($totals): int {
            $row = $totals[$category] ?? ['inflow' => 0, 'outflow' => 0];

            return $row['inflow'] - $row['outflow'];
        };

        $netOutflow = function (string $category) use ($totals): int {
            $row = $totals[$category] ?? ['inflow' => 0, 'outflow' => 0];

            return $row['outflow'] - $row['inflow'];
        };

        $recognizedRevenue = $this->ledger->recognizedRevenueMinor();
        $operatingExpenses = $netOutflow(FinanceTransaction::CATEGORY_OPERATING_EXPENSE)
            + $netOutflow(FinanceTransaction::CATEGORY_PARTNER_REIMBURSEMENT)
            + $this->ledger->recognizedPartnerExpenseMinor();
        $operatingProfit = $recognizedRevenue - $operatingExpenses;

        $partnerPayables = $this->ledger->partnerExpensePayableSummaries();
        $pendingExpenseApprovals = $this->ledger->pendingPartnerExpenseApprovalCount();
        $outstandingPartnerExpensePayableMinor = 0;
        foreach ($partnerPayables as $row) {
            $outstandingPartnerExpensePayableMinor += Money::toMinor($row['outstandingPayable']);
        }

        $accountBalances = FinanceAccount::query()
            ->orderBy('name')
            ->get()
            ->map(fn (FinanceAccount $account) => [
                'id' => $account->id,
                'name' => $account->name,
                'type' => $account->type,
                'currency' => $account->currency,
                'isActive' => (bool) $account->is_active,
                'openingBalance' => $account->opening_balance,
                'balance' => Money::fromMinor($this->ledger->accountBalanceMinor($account)),
            ]);

        $recentQuery = FinanceTransaction::query()
            ->with(['account:id,name', 'partner:id,name'])
            ->orderByDesc('transaction_date')
            ->orderByDesc('id');

        if ($from !== null) {
            $recentQuery->whereDate('transaction_date', '>=', $from);
        }

        if ($to !== null) {
            $recentQuery->whereDate('transaction_date', '<=', $to);
        }

        $recent = $recentQuery->limit(10)->get()->map(fn (FinanceTransaction $transaction) => [
            'id' => $transaction->id,
            'transactionNumber' => $transaction->transaction_number,
            'accountName' => $transaction->account?->name,
            'partnerName' => $transaction->partner?->name,
            'category' => $transaction->category,
            'direction' => $transaction->direction,
            'amount' => $transaction->amount,
            'transactionDate' => $transaction->transaction_date?->toDateString(),
            'description' => $transaction->description,
            'isReversal' => $transaction->category === FinanceTransaction::CATEGORY_REVERSAL,
        ]);

        $activeRules = ProfitShareRule::query()
            ->with('partner:id,name')
            ->effectiveOn(now()->toDateString())
            ->orderBy('rule_key')
            ->orderBy('partner_id')
            ->get()
            ->map(fn (ProfitShareRule $rule) => [
                'partnerId' => $rule->partner_id,
                'partnerName' => $rule->partner?->name,
                'sharePercentage' => $rule->share_percentage,
                'ruleKey' => $rule->rule_key,
            ]);

        $netDrawings = $netOutflow(FinanceTransaction::CATEGORY_PARTNER_WITHDRAWAL)
            - $netInflow(FinanceTransaction::CATEGORY_PARTNER_WITHDRAWAL_RETURN);

        return response()->json([
            'success' => true,
            'data' => [
                'currency' => config('finance.currency', 'INR'),
                'period' => ['from' => $from, 'to' => $to],
                'summary' => [
                    'recognizedRevenue' => Money::fromMinor($recognizedRevenue),
                    'recordedOperatingExpenses' => Money::fromMinor($operatingExpenses),
                    'operatingProfit' => Money::fromMinor($operatingProfit),
                    'cashRevenueReceipts' => Money::fromMinor($netInflow(FinanceTransaction::CATEGORY_REVENUE_RECEIPT)),
                    'refunds' => Money::fromMinor($netOutflow(FinanceTransaction::CATEGORY_REFUND)),
                    'capitalContributions' => Money::fromMinor($netInflow(FinanceTransaction::CATEGORY_CAPITAL_CONTRIBUTION)),
                    'partnerReimbursements' => Money::fromMinor($netOutflow(FinanceTransaction::CATEGORY_PARTNER_REIMBURSEMENT)),
                    'partnerExpenseSettlements' => Money::fromMinor($netOutflow(FinanceTransaction::CATEGORY_PARTNER_EXPENSE_SETTLEMENT)),
                    'partnerWithdrawals' => Money::fromMinor($netDrawings),
                    'withdrawalReturns' => Money::fromMinor($netInflow(FinanceTransaction::CATEGORY_PARTNER_WITHDRAWAL_RETURN)),
                    'profitDistributions' => Money::fromMinor($netOutflow(FinanceTransaction::CATEGORY_PROFIT_DISTRIBUTION)),
                    'loanPrincipalReceived' => Money::fromMinor($netInflow(FinanceTransaction::CATEGORY_PARTNER_LOAN_IN)),
                    'loanPrincipalGiven' => Money::fromMinor($netOutflow(FinanceTransaction::CATEGORY_PARTNER_LOAN_OUT)),
                    'outstandingPartnerExpensePayables' => Money::fromMinor($outstandingPartnerExpensePayableMinor),
                    'pendingPartnerExpenseApprovals' => $pendingExpenseApprovals,
                ],
                'basisNote' => 'Operating profit is recognized paid revenue minus recorded and recognized operating expenses (including approved partner-paid expenses). Approved partner expenses create payable without cash movement; settlements are separate cash outflows, not expenses. Withdrawals are net of returns; pending/rejected expenses are excluded from finalized totals.',
                'accountBalances' => $accountBalances,
                'partnerLoans' => $this->ledger->loanSummaries(),
                'partnerExpensePayables' => $partnerPayables,
                'activeProfitShares' => $activeRules,
                'recentTransactions' => $recent,
            ],
        ]);
    }
}
