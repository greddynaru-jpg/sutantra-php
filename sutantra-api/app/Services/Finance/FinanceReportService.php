<?php

namespace App\Services\Finance;

use App\Models\FinanceAccount;
use App\Models\FinanceTransaction;
use App\Models\Partner;
use App\Models\PartnerLoan;
use Carbon\CarbonImmutable;

/**
 * Read-only report builders. Every figure is derived from the same authoritative
 * sources used by the dashboard: paid orders for revenue, the posted finance
 * ledger for cash movements, and partner_loans for principal. Report rows are
 * returned as neutral data so the controller can render JSON or CSV from one
 * computation.
 */
final class FinanceReportService
{
    public function __construct(private readonly FinanceLedgerService $ledger)
    {
    }

    /**
     * Profit & loss for a reporting period. Loan principal, capital, drawings
     * and distributions are shown below operating profit, never inside it.
     *
     * @return array<string, mixed>
     */
    public function pnl(?string $from, ?string $to): array
    {
        $totals = $this->ledger->categoryTotalsMinor($from, $to);
        $revenue = $this->ledger->recognizedRevenueMinor($from, $to);
        $expenses = $this->operatingExpenses($totals);
        $operatingProfit = $revenue - $expenses;

        $lines = [
            $this->line('Revenue', 'Recognized paid revenue (orders)', $revenue),
            $this->line('Revenue', 'Cash revenue receipts', $this->netInflow($totals, FinanceTransaction::CATEGORY_REVENUE_RECEIPT)),
            $this->line('Revenue', 'Refunds', $this->netOutflow($totals, FinanceTransaction::CATEGORY_REFUND)),
            $this->line('Expenses', 'Operating expenses', $this->netOutflow($totals, FinanceTransaction::CATEGORY_OPERATING_EXPENSE)),
            $this->line('Expenses', 'Partner reimbursements', $this->netOutflow($totals, FinanceTransaction::CATEGORY_PARTNER_REIMBURSEMENT)),
            $this->line('Profit', 'Operating profit', $operatingProfit),
            $this->line('Below the line', 'Capital contributions', $this->netInflow($totals, FinanceTransaction::CATEGORY_CAPITAL_CONTRIBUTION)),
            $this->line('Below the line', 'Partner drawings', $this->netOutflow($totals, FinanceTransaction::CATEGORY_PARTNER_WITHDRAWAL)),
            $this->line('Below the line', 'Loan principal received', $this->netInflow($totals, FinanceTransaction::CATEGORY_PARTNER_LOAN_IN)),
            $this->line('Below the line', 'Loan principal given', $this->netOutflow($totals, FinanceTransaction::CATEGORY_PARTNER_LOAN_OUT)),
            $this->line('Below the line', 'Profit distributions', $this->netOutflow($totals, FinanceTransaction::CATEGORY_PROFIT_DISTRIBUTION)),
        ];

        return [
            'period' => ['from' => $from, 'to' => $to],
            'lines' => $lines,
            'summary' => [
                'recognizedRevenue' => Money::fromMinor($revenue),
                'operatingExpenses' => Money::fromMinor($expenses),
                'operatingProfit' => Money::fromMinor($operatingProfit),
            ],
            'basisNote' => 'Operating profit is recognized paid revenue (paid, not cancelled) minus recorded operating expenses and partner reimbursements. Capital, drawings, loan principal and distributions are reported separately and are not expenses.',
        ];
    }

    /**
     * Balance-sheet style position as at a date. The balancing difference is
     * exposed rather than hidden: recognized revenue is order-based while cash
     * movements are ledger-based, so the two independent sources can differ.
     *
     * @return array<string, mixed>
     */
    public function balanceSheet(?string $asOf): array
    {
        $cash = 0;

        foreach (FinanceAccount::query()->orderBy('name')->get() as $account) {
            if ($asOf !== null && $account->created_at !== null
                && $account->created_at->toDateString() > $asOf) {
                continue;
            }

            $cash += $this->ledger->accountBalanceMinorAt($account, $asOf);
        }

        $loanReceivable = 0;
        $loanPayable = 0;

        foreach (PartnerLoan::query()->with('partner:id,name')->get() as $loan) {
            $outstanding = $this->ledger->loanOutstandingMinor($loan, $asOf);

            if ($loan->direction === PartnerLoan::DIRECTION_OUT) {
                $loanReceivable += $outstanding;
            } else {
                $loanPayable += $outstanding;
            }
        }

        $totals = $this->ledger->categoryTotalsMinor(null, $asOf);
        $capital = $this->netInflow($totals, FinanceTransaction::CATEGORY_CAPITAL_CONTRIBUTION);
        $drawings = $this->netOutflow($totals, FinanceTransaction::CATEGORY_PARTNER_WITHDRAWAL);
        $distributions = $this->netOutflow($totals, FinanceTransaction::CATEGORY_PROFIT_DISTRIBUTION);
        $retained = $this->ledger->recognizedRevenueMinor(null, $asOf) - $this->operatingExpenses($totals);
        $equity = $capital - $drawings - $distributions + $retained;

        $assets = $cash + $loanReceivable;
        $liabilitiesAndEquity = $loanPayable + $equity;

        $lines = [
            $this->line('Assets', 'Cash and bank balances', $cash),
            $this->line('Assets', 'Partner loan receivables', $loanReceivable),
            $this->line('Assets', 'Total assets', $assets),
            $this->line('Liabilities', 'Partner loan payables', $loanPayable),
            $this->line('Equity', 'Capital contributions', $capital),
            $this->line('Equity', 'Less: partner drawings', -$drawings),
            $this->line('Equity', 'Less: profit distributions', -$distributions),
            $this->line('Equity', 'Retained operating profit', $retained),
            $this->line('Equity', 'Total equity', $equity),
            $this->line('Total', 'Liabilities and equity', $liabilitiesAndEquity),
            $this->line('Reconciliation', 'Balancing difference (assets less liabilities and equity)', $assets - $liabilitiesAndEquity),
        ];

        return [
            'asOf' => $asOf,
            'lines' => $lines,
            'summary' => [
                'cashAndBank' => Money::fromMinor($cash),
                'loanReceivables' => Money::fromMinor($loanReceivable),
                'loanPayables' => Money::fromMinor($loanPayable),
                'equity' => Money::fromMinor($equity),
                'balancingDifference' => Money::fromMinor($assets - $liabilitiesAndEquity),
            ],
            'basisNote' => 'Cash is taken from finance accounts and posted ledger transactions. Partner loans are split into receivables (given) and payables (received). Revenue is order-based, so a balancing difference is shown transparently rather than forced to zero.',
        ];
    }

    /**
     * Cash flow for a period, split into operating and financing sections.
     *
     * @return array<string, mixed>
     */
    public function cashFlow(?string $from, ?string $to): array
    {
        $totals = $this->ledger->categoryTotalsMinor($from, $to);

        $operating = $this->netInflow($totals, FinanceTransaction::CATEGORY_REVENUE_RECEIPT)
            - $this->netOutflow($totals, FinanceTransaction::CATEGORY_REFUND)
            - $this->netOutflow($totals, FinanceTransaction::CATEGORY_OPERATING_EXPENSE)
            - $this->netOutflow($totals, FinanceTransaction::CATEGORY_PARTNER_REIMBURSEMENT);

        $financing = $this->netInflow($totals, FinanceTransaction::CATEGORY_CAPITAL_CONTRIBUTION)
            - $this->netOutflow($totals, FinanceTransaction::CATEGORY_PARTNER_WITHDRAWAL)
            + $this->netInflow($totals, FinanceTransaction::CATEGORY_PARTNER_LOAN_IN)
            - $this->netOutflow($totals, FinanceTransaction::CATEGORY_PARTNER_LOAN_OUT)
            + $this->netInflow($totals, FinanceTransaction::CATEGORY_PARTNER_LOAN_REPAYMENT)
            - $this->netOutflow($totals, FinanceTransaction::CATEGORY_PROFIT_DISTRIBUTION);

        $adjustments = $this->netInflow($totals, FinanceTransaction::CATEGORY_ADJUSTMENT);
        $netMovement = $operating + $financing + $adjustments;

        $dayBefore = $from !== null
            ? CarbonImmutable::parse($from)->subDay()->toDateString()
            : null;
        $openingCash = $this->cashAt($dayBefore);
        $closingCash = $this->cashAt($to);

        $lines = [
            $this->line('Operating', 'Cash revenue receipts', $this->netInflow($totals, FinanceTransaction::CATEGORY_REVENUE_RECEIPT)),
            $this->line('Operating', 'Refunds paid', -$this->netOutflow($totals, FinanceTransaction::CATEGORY_REFUND)),
            $this->line('Operating', 'Operating expenses paid', -$this->netOutflow($totals, FinanceTransaction::CATEGORY_OPERATING_EXPENSE)),
            $this->line('Operating', 'Partner reimbursements paid', -$this->netOutflow($totals, FinanceTransaction::CATEGORY_PARTNER_REIMBURSEMENT)),
            $this->line('Operating', 'Net cash from operating activities', $operating),
            $this->line('Financing', 'Capital contributions received', $this->netInflow($totals, FinanceTransaction::CATEGORY_CAPITAL_CONTRIBUTION)),
            $this->line('Financing', 'Partner drawings paid', -$this->netOutflow($totals, FinanceTransaction::CATEGORY_PARTNER_WITHDRAWAL)),
            $this->line('Financing', 'Partner loan principal received', $this->netInflow($totals, FinanceTransaction::CATEGORY_PARTNER_LOAN_IN)),
            $this->line('Financing', 'Partner loan principal given', -$this->netOutflow($totals, FinanceTransaction::CATEGORY_PARTNER_LOAN_OUT)),
            $this->line('Financing', 'Loan repayments (net)', $this->netInflow($totals, FinanceTransaction::CATEGORY_PARTNER_LOAN_REPAYMENT)),
            $this->line('Financing', 'Profit distributions paid', -$this->netOutflow($totals, FinanceTransaction::CATEGORY_PROFIT_DISTRIBUTION)),
            $this->line('Financing', 'Net cash from financing activities', $financing),
            $this->line('Other', 'Manual adjustments', $adjustments),
            $this->line('Summary', 'Net cash movement', $netMovement),
            $this->line('Summary', 'Opening cash', $openingCash),
            $this->line('Summary', 'Closing cash', $closingCash),
        ];

        return [
            'period' => ['from' => $from, 'to' => $to],
            'lines' => $lines,
            'summary' => [
                'operatingCashFlow' => Money::fromMinor($operating),
                'financingCashFlow' => Money::fromMinor($financing),
                'netCashMovement' => Money::fromMinor($netMovement),
                'openingCash' => Money::fromMinor($openingCash),
                'closingCash' => Money::fromMinor($closingCash),
            ],
            'basisNote' => 'Only posted ledger cash movements are included. Loan principal and drawings are financing flows, not operating expenses.',
        ];
    }

    /**
     * One block of category movements per partner, including loan exposure.
     *
     * @return array<int, array<string, mixed>>
     */
    public function partnerStatements(?string $from, ?string $to): array
    {
        return Partner::query()
            ->orderBy('name')
            ->get()
            ->map(function (Partner $partner) use ($from, $to): array {
                $totals = $this->ledger->categoryTotalsMinor($from, $to, $partner->id);
                $lines = [];

                foreach ($totals as $category => $row) {
                    $lines[] = [
                        'category' => $category,
                        'inflow' => Money::fromMinor($row['inflow']),
                        'outflow' => Money::fromMinor($row['outflow']),
                        'net' => Money::fromMinor($row['inflow'] - $row['outflow']),
                    ];
                }

                $loans = PartnerLoan::query()
                    ->where('partner_id', $partner->id)
                    ->with('partner:id,name')
                    ->get();

                $loanPayable = 0;
                $loanReceivable = 0;

                foreach ($loans as $loan) {
                    $outstanding = $this->ledger->loanOutstandingMinor($loan);
                    $loanPayable += $loan->direction === PartnerLoan::DIRECTION_IN ? $outstanding : 0;
                    $loanReceivable += $loan->direction === PartnerLoan::DIRECTION_OUT ? $outstanding : 0;
                }

                return [
                    'partnerId' => $partner->id,
                    'partnerName' => $partner->name,
                    'lines' => $lines,
                    'loanPayable' => Money::fromMinor($loanPayable),
                    'loanReceivable' => Money::fromMinor($loanReceivable),
                ];
            })
            ->all();
    }

    /**
     * Flat ledger export rows with the same filters as the ledger endpoint.
     *
     * @param  array<string, mixed>  $filters
     * @return array<int, array<string, mixed>>
     */
    public function ledgerRows(array $filters): array
    {
        $query = FinanceTransaction::query()
            ->with(['account:id,name', 'partner:id,name', 'creator:id,name']);

        if (isset($filters['account_id'])) {
            $query->where('account_id', $filters['account_id']);
        }

        if (isset($filters['partner_id'])) {
            $query->where('partner_id', $filters['partner_id']);
        }

        if (isset($filters['category'])) {
            $query->where('category', $filters['category']);
        }

        if (isset($filters['direction'])) {
            $query->where('direction', $filters['direction']);
        }

        if (isset($filters['from'])) {
            $query->whereDate('transaction_date', '>=', $filters['from']);
        }

        if (isset($filters['to'])) {
            $query->whereDate('transaction_date', '<=', $filters['to']);
        }

        return $query->orderBy('transaction_date')
            ->orderBy('id')
            ->get()
            ->map(fn (FinanceTransaction $transaction): array => [
                'transactionNumber' => $transaction->transaction_number,
                'transactionDate' => $transaction->transaction_date?->toDateString(),
                'accountName' => $transaction->account?->name,
                'partnerName' => $transaction->partner?->name,
                'category' => $transaction->category,
                'direction' => $transaction->direction,
                'amount' => $transaction->amount,
                'description' => $transaction->description,
                'recordedBy' => $transaction->creator?->name,
                'isReversal' => $transaction->category === FinanceTransaction::CATEGORY_REVERSAL ? 'YES' : 'NO',
            ])
            ->all();
    }

    // ── Internal helpers ──────────────────────────────────────────────

    private function cashAt(?string $date): int
    {
        $total = 0;

        foreach (FinanceAccount::query()->get() as $account) {
            if ($date !== null && $account->created_at !== null
                && $account->created_at->toDateString() > $date) {
                continue;
            }

            $total += $this->ledger->accountBalanceMinorAt($account, $date);
        }

        return $total;
    }

    /**
     * @param  array<string, array{inflow: int, outflow: int}>  $totals
     */
    private function operatingExpenses(array $totals): int
    {
        return $this->netOutflow($totals, FinanceTransaction::CATEGORY_OPERATING_EXPENSE)
            + $this->netOutflow($totals, FinanceTransaction::CATEGORY_PARTNER_REIMBURSEMENT);
    }

    /**
     * @param  array<string, array{inflow: int, outflow: int}>  $totals
     */
    private function netOutflow(array $totals, string $category): int
    {
        $row = $totals[$category] ?? ['inflow' => 0, 'outflow' => 0];

        return $row['outflow'] - $row['inflow'];
    }

    /**
     * @param  array<string, array{inflow: int, outflow: int}>  $totals
     */
    private function netInflow(array $totals, string $category): int
    {
        $row = $totals[$category] ?? ['inflow' => 0, 'outflow' => 0];

        return $row['inflow'] - $row['outflow'];
    }

    /**
     * @return array<string, mixed>
     */
    private function line(string $section, string $lineItem, int $amountMinor): array
    {
        return [
            'section' => $section,
            'lineItem' => $lineItem,
            'amount' => Money::fromMinor($amountMinor),
        ];
    }
}
