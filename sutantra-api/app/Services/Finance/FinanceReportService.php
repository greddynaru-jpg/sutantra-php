<?php

namespace App\Services\Finance;

use App\Models\FinanceAccount;
use App\Models\FinanceTransaction;
use App\Models\Order;
use App\Models\Partner;
use App\Models\PartnerExpense;
use App\Models\PartnerLoan;
use App\Models\ProfitAllocation;
use App\Models\ProfitAllocationPartner;
use Carbon\CarbonImmutable;
use Illuminate\Pagination\LengthAwarePaginator;

/**
 * Read-only report builders. Every figure is derived from authoritative
 * sources: paid orders for revenue, posted finance ledger for cash movements,
 * expenses subledger for accrual-lite recognized partner-paid expenses
 * and payables, and partner_loans for principal.
 */
final class FinanceReportService
{
    // Logical report types. These are presentation categories derived from
    // existing posted records; they are not new accounting categories.
    public const LEDGER_TYPE_EXPENSE = 'EXPENSE';
    public const LEDGER_TYPE_REFUND = 'REFUND';
    public const LEDGER_TYPE_PAYMENT = 'PAYMENT';
    public const LEDGER_TYPE_WITHDRAWAL = 'WITHDRAWAL';
    public const LEDGER_TYPE_PROFIT = 'PROFIT';
    public const LEDGER_TYPE_LOSS = 'LOSS';

    public const LEDGER_TYPES = [
        self::LEDGER_TYPE_EXPENSE,
        self::LEDGER_TYPE_REFUND,
        self::LEDGER_TYPE_PAYMENT,
        self::LEDGER_TYPE_WITHDRAWAL,
        self::LEDGER_TYPE_PROFIT,
        self::LEDGER_TYPE_LOSS,
    ];

    /**
     * Categories that represent cash paid by the business to/for a partner.
     */
    private const PARTNER_PAYMENT_CATEGORIES = [
        FinanceTransaction::CATEGORY_PARTNER_EXPENSE_SETTLEMENT,
        FinanceTransaction::CATEGORY_PARTNER_REIMBURSEMENT,
        FinanceTransaction::CATEGORY_PROFIT_DISTRIBUTION,
    ];

    public function __construct(private readonly FinanceLedgerService $ledger)
    {
    }

    /**
     * @return array<string, mixed>
     */
    public function pnl(?string $from, ?string $to): array
    {
        $totals = $this->ledger->categoryTotalsMinor($from, $to);
        $revenue = $this->ledger->recognizedRevenueMinor($from, $to);
        $recordedOperating = $this->netOutflow($totals, FinanceTransaction::CATEGORY_OPERATING_EXPENSE);
        $legacyReimbursements = $this->netOutflow($totals, FinanceTransaction::CATEGORY_PARTNER_REIMBURSEMENT);
        $recognizedPartnerExpenses = $this->ledger->recognizedPartnerExpenseMinor($from, $to);
        $expenses = $recordedOperating + $legacyReimbursements + $recognizedPartnerExpenses;
        $operatingProfit = $revenue - $expenses;

        $partnerPayable = $this->ledger->partnerExpensePayableMinor(null, $to);

        $lines = [
            $this->line('Revenue', 'Recognized paid revenue (orders)', $revenue),
            $this->line('Revenue', 'Cash revenue receipts', $this->netInflow($totals, FinanceTransaction::CATEGORY_REVENUE_RECEIPT)),
            $this->line('Revenue', 'Refunds', $this->netOutflow($totals, FinanceTransaction::CATEGORY_REFUND)),
            $this->line('Expenses', 'Operating expenses', $recordedOperating),
            $this->line('Expenses', 'Partner reimbursements (legacy cash)', $legacyReimbursements),
            $this->line('Expenses', 'Partner-paid expenses (recognized)', $recognizedPartnerExpenses),
            $this->line('Expenses', 'Partner expense settlements paid (not an expense)', $this->netOutflow($totals, FinanceTransaction::CATEGORY_PARTNER_EXPENSE_SETTLEMENT)),
            $this->line('Profit', 'Operating profit', $operatingProfit),
            $this->line('Below the line', 'Capital contributions', $this->netInflow($totals, FinanceTransaction::CATEGORY_CAPITAL_CONTRIBUTION)),
            $this->line('Below the line', 'Partner drawings', $this->netOutflow($totals, FinanceTransaction::CATEGORY_PARTNER_WITHDRAWAL)),
            $this->line('Below the line', 'Partner withdrawal returns', $this->netInflow($totals, FinanceTransaction::CATEGORY_PARTNER_WITHDRAWAL_RETURN)),
            $this->line('Below the line', 'Loan principal received', $this->netInflow($totals, FinanceTransaction::CATEGORY_PARTNER_LOAN_IN)),
            $this->line('Below the line', 'Loan principal given', $this->netOutflow($totals, FinanceTransaction::CATEGORY_PARTNER_LOAN_OUT)),
            $this->line('Below the line', 'Profit distributions', $this->netOutflow($totals, FinanceTransaction::CATEGORY_PROFIT_DISTRIBUTION)),
            $this->line('Liabilities', 'Outstanding partner expense payable', $partnerPayable),
        ];

        return [
            'period' => ['from' => $from, 'to' => $to],
            'lines' => $lines,
            'summary' => [
                'recognizedRevenue' => Money::fromMinor($revenue),
                'operatingExpenses' => Money::fromMinor($expenses),
                'operatingProfit' => Money::fromMinor($operatingProfit),
                'outstandingPartnerExpensePayable' => Money::fromMinor($partnerPayable),
            ],
            'basisNote' => 'Operating profit is recognized paid revenue (paid, not cancelled) minus recorded operating expenses and recognized partner-paid expenses. Partner-paid expenses are recognized on approval (no cash movement); settlements reduce payable and cash but are not expenses. Pending/rejected expenses, capital, drawings, withdrawal returns, loan principal and distributions are reported separately and are not expenses.',
        ];
    }

    /**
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
        $drawings = $this->netDrawings($totals);
        $distributions = $this->netOutflow($totals, FinanceTransaction::CATEGORY_PROFIT_DISTRIBUTION);
        $recordedOperating = $this->netOutflow($totals, FinanceTransaction::CATEGORY_OPERATING_EXPENSE);
        $legacyReimbursements = $this->netOutflow($totals, FinanceTransaction::CATEGORY_PARTNER_REIMBURSEMENT);
        $recognizedPartnerExpenses = $this->ledger->recognizedPartnerExpenseMinor(null, $asOf);
        $operatingExpenses = $recordedOperating + $legacyReimbursements + $recognizedPartnerExpenses;
        $retained = $this->ledger->recognizedRevenueMinor(null, $asOf) - $operatingExpenses;
        $partnerExpensePayable = $this->ledger->partnerExpensePayableMinor(null, $asOf);
        $equity = $capital - $drawings - $distributions + $retained;

        $assets = $cash + $loanReceivable;
        $liabilities = $loanPayable + $partnerExpensePayable;
        $liabilitiesAndEquity = $liabilities + $equity;

        $lines = [
            $this->line('Assets', 'Cash and bank balances', $cash),
            $this->line('Assets', 'Partner loan receivables', $loanReceivable),
            $this->line('Assets', 'Total assets', $assets),
            $this->line('Liabilities', 'Partner loan payables', $loanPayable),
            $this->line('Liabilities', 'Partner expense payables (outstanding)', $partnerExpensePayable),
            $this->line('Equity', 'Capital contributions', $capital),
            $this->line('Equity', 'Less: partner drawings (net of returns)', -$drawings),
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
                'partnerExpensePayables' => Money::fromMinor($partnerExpensePayable),
                'equity' => Money::fromMinor($equity),
                'balancingDifference' => Money::fromMinor($assets - $liabilitiesAndEquity),
            ],
            'basisNote' => 'Cash is taken from finance accounts and posted ledger transactions. Recognized partner-paid expenses create partner expense payables at approval (no cash movement) until settled separately. Revenue is order-based, so a balancing difference is shown transparently rather than forced to zero.',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function cashFlow(?string $from, ?string $to): array
    {
        $totals = $this->ledger->categoryTotalsMinor($from, $to);

        $operating = $this->netInflow($totals, FinanceTransaction::CATEGORY_REVENUE_RECEIPT)
            - $this->netOutflow($totals, FinanceTransaction::CATEGORY_REFUND)
            - $this->netOutflow($totals, FinanceTransaction::CATEGORY_OPERATING_EXPENSE)
            - $this->netOutflow($totals, FinanceTransaction::CATEGORY_PARTNER_REIMBURSEMENT)
            - $this->netOutflow($totals, FinanceTransaction::CATEGORY_PARTNER_EXPENSE_SETTLEMENT);

        $financing = $this->netInflow($totals, FinanceTransaction::CATEGORY_CAPITAL_CONTRIBUTION)
            - $this->netOutflow($totals, FinanceTransaction::CATEGORY_PARTNER_WITHDRAWAL)
            + $this->netInflow($totals, FinanceTransaction::CATEGORY_PARTNER_WITHDRAWAL_RETURN)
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
            $this->line('Operating', 'Partner reimbursements paid (legacy)', -$this->netOutflow($totals, FinanceTransaction::CATEGORY_PARTNER_REIMBURSEMENT)),
            $this->line('Operating', 'Partner expense settlements paid', -$this->netOutflow($totals, FinanceTransaction::CATEGORY_PARTNER_EXPENSE_SETTLEMENT)),
            $this->line('Operating', 'Net cash from operating activities', $operating),
            $this->line('Financing', 'Capital contributions received', $this->netInflow($totals, FinanceTransaction::CATEGORY_CAPITAL_CONTRIBUTION)),
            $this->line('Financing', 'Partner drawings paid', -$this->netOutflow($totals, FinanceTransaction::CATEGORY_PARTNER_WITHDRAWAL)),
            $this->line('Financing', 'Partner withdrawal returns received', $this->netInflow($totals, FinanceTransaction::CATEGORY_PARTNER_WITHDRAWAL_RETURN)),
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
            'basisNote' => 'Only posted ledger cash movements are included. Partner-paid expenses are recognized on approval without cash movement; settlements are separate cash outflows and not operating expenses. Withdrawals, returns, loan principal and distributions are not operating expenses.',
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function partnerStatements(?string $from, ?string $to): array
    {
        $statements = Partner::query()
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

                $recognizedExpenses = $this->ledger->recognizedPartnerExpenseMinor($from, $to, $partner->id);
                $expensePayable = $this->ledger->partnerExpensePayableMinor($partner->id);

                $loans = PartnerLoan::query()
                    ->where('partner_id', $partner->id)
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
                    'recognizedPartnerExpenses' => Money::fromMinor($recognizedExpenses),
                    'partnerExpensePayable' => Money::fromMinor($expensePayable),
                    'loanPayable' => Money::fromMinor($loanPayable),
                    'loanReceivable' => Money::fromMinor($loanReceivable),
                ];
            })
            ->all();

        return $statements;
    }

    /**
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

    /**
     * Consolidated Partner Ledger report.
     *
     * This is a read-only projection of already posted records. Each logical
     * event appears once: a partner expense is taken from the expense
     * subledger (not from both balanced journal legs), settlements and cash
     * movements come from posted finance_transactions, and profit/loss
     * allocations come from finalized allocation partner rows. Order payments
     * are deliberately excluded because they carry no partner attribution.
     *
     * Amounts are always positive; `sign` indicates the partner-ledger effect
     * (+1 increases the amount due to the partner, -1 reduces it).
     *
     * @param  array<string, mixed>  $filters
     */
    public function partnerLedger(array $filters): LengthAwarePaginator
    {
        $partnerId = isset($filters['partner_id']) && $filters['partner_id'] !== ''
            ? (int) $filters['partner_id']
            : null;
        $type = $filters['type'] ?? null;
        $from = $filters['from'] ?? null;
        $to = $filters['to'] ?? null;
        $page = max(1, (int) ($filters['page'] ?? 1));
        $perPage = min(100, max(1, (int) ($filters['per_page'] ?? 20)));

        $rows = collect();

        if ($type === null || $type === self::LEDGER_TYPE_EXPENSE) {
            $expenses = PartnerExpense::query()
                ->with('partner:id,name')
                ->where('is_test', false)
                ->whereIn('status', PartnerExpense::RECOGNIZED_STATUSES)
                ->where('posting_status', PartnerExpense::POSTING_POSTED)
                ->when($partnerId !== null, fn ($query) => $query->where('partner_id', $partnerId))
                ->when($from !== null, fn ($query) => $query->whereDate('expense_date', '>=', $from))
                ->when($to !== null, fn ($query) => $query->whereDate('expense_date', '<=', $to))
                ->orderByDesc('expense_date')
                ->orderByDesc('id')
                ->get();

            foreach ($expenses as $expense) {
                $description = 'Partner expense #'.$expense->id.': '.$expense->description;
                if ($expense->reference !== null && $expense->reference !== '') {
                    $description .= ' ('.$expense->reference.')';
                }

                $rows->push($this->ledgerRow(
                    'expense:'.$expense->id,
                    $expense->expense_date?->toDateString(),
                    $description,
                    $expense->partner?->name,
                    self::LEDGER_TYPE_EXPENSE,
                    $expense->amount,
                    // Partner-funded expenses create a payable; business-funded
                    // expenses are a direct business outflow.
                    $expense->isPartnerFunded() ? 1 : -1,
                    $expense->id
                ));
            }
        }

        if ($type === null || in_array($type, [self::LEDGER_TYPE_PAYMENT, self::LEDGER_TYPE_REFUND], true)) {
            $payments = FinanceTransaction::query()
                ->with('partner:id,name')
                ->where('status', FinanceTransaction::STATUS_POSTED)
                ->whereIn('category', self::PARTNER_PAYMENT_CATEGORIES)
                ->whereNotNull('partner_id')
                ->when($partnerId !== null, fn ($query) => $query->where('partner_id', $partnerId))
                ->when($from !== null, fn ($query) => $query->whereDate('transaction_date', '>=', $from))
                ->when($to !== null, fn ($query) => $query->whereDate('transaction_date', '<=', $to))
                ->orderByDesc('transaction_date')
                ->orderByDesc('id')
                ->get();

            foreach ($payments as $payment) {
                if ($type !== null && $type !== self::LEDGER_TYPE_PAYMENT) {
                    continue;
                }

                $rows->push($this->ledgerRow(
                    'payment:'.$payment->id,
                    $payment->transaction_date?->toDateString(),
                    $payment->description,
                    $payment->partner?->name,
                    self::LEDGER_TYPE_PAYMENT,
                    $payment->amount,
                    -1,
                    $payment->id
                ));
            }

            // Reversals of partner payments are refunds back to the business or
            // restoration of the partner payable. They are separate posted
            // events, never a rewrite of the original payment.
            $refunds = FinanceTransaction::query()
                ->with(['partner:id,name', 'reversalOf:id,category,description'])
                ->where('status', FinanceTransaction::STATUS_POSTED)
                ->where('category', FinanceTransaction::CATEGORY_REVERSAL)
                ->whereNotNull('partner_id')
                ->whereHas('reversalOf', function ($query) {
                    $query->whereIn('category', self::PARTNER_PAYMENT_CATEGORIES);
                })
                ->when($partnerId !== null, fn ($query) => $query->where('partner_id', $partnerId))
                ->when($from !== null, fn ($query) => $query->whereDate('transaction_date', '>=', $from))
                ->when($to !== null, fn ($query) => $query->whereDate('transaction_date', '<=', $to))
                ->orderByDesc('transaction_date')
                ->orderByDesc('id')
                ->get();

            foreach ($refunds as $refund) {
                if ($type !== null && $type !== self::LEDGER_TYPE_REFUND) {
                    continue;
                }

                $rows->push($this->ledgerRow(
                    'refund:'.$refund->id,
                    $refund->transaction_date?->toDateString(),
                    'Refund: '.($refund->reversalOf?->description ?? $refund->description),
                    $refund->partner?->name,
                    self::LEDGER_TYPE_REFUND,
                    $refund->amount,
                    1,
                    $refund->id
                ));
            }
        }

        if ($type === null || $type === self::LEDGER_TYPE_WITHDRAWAL) {
            $withdrawals = FinanceTransaction::query()
                ->with('partner:id,name')
                ->where('status', FinanceTransaction::STATUS_POSTED)
                ->whereIn('category', [
                    FinanceTransaction::CATEGORY_PARTNER_WITHDRAWAL,
                    FinanceTransaction::CATEGORY_PARTNER_WITHDRAWAL_RETURN,
                ])
                ->whereNotNull('partner_id')
                ->when($partnerId !== null, fn ($query) => $query->where('partner_id', $partnerId))
                ->when($from !== null, fn ($query) => $query->whereDate('transaction_date', '>=', $from))
                ->when($to !== null, fn ($query) => $query->whereDate('transaction_date', '<=', $to))
                ->orderByDesc('transaction_date')
                ->orderByDesc('id')
                ->get();

            foreach ($withdrawals as $withdrawal) {
                $rows->push($this->ledgerRow(
                    'withdrawal:'.$withdrawal->id,
                    $withdrawal->transaction_date?->toDateString(),
                    $withdrawal->description,
                    $withdrawal->partner?->name,
                    self::LEDGER_TYPE_WITHDRAWAL,
                    $withdrawal->amount,
                    $withdrawal->category === FinanceTransaction::CATEGORY_PARTNER_WITHDRAWAL ? -1 : 1,
                    $withdrawal->id
                ));
            }
        }

        if ($type === null || in_array($type, [self::LEDGER_TYPE_PROFIT, self::LEDGER_TYPE_LOSS], true)) {
            $allocations = ProfitAllocationPartner::query()
                ->with([
                    'partner:id,name',
                    'allocation:id,allocation_number,period_start,period_end,status,operating_profit,finalized_at,reversal_of_id',
                ])
                ->whereHas('allocation', function ($query) use ($from, $to) {
                    $query->where('status', ProfitAllocation::STATUS_FINALIZED)
                        ->whereNull('reversal_of_id')
                        ->when($from !== null, fn ($q) => $q->whereDate('finalized_at', '>=', $from))
                        ->when($to !== null, fn ($q) => $q->whereDate('finalized_at', '<=', $to));
                })
                ->when($partnerId !== null, fn ($query) => $query->where('partner_id', $partnerId))
                ->get();

            foreach ($allocations as $allocationRow) {
                $allocation = $allocationRow->allocation;
                if ($allocation === null) {
                    continue;
                }

                $amountMinor = Money::toMinor($allocationRow->allocated_amount);
                $isLoss = $amountMinor < 0 || Money::toMinor($allocation->operating_profit) < 0;
                $reportType = $isLoss ? self::LEDGER_TYPE_LOSS : self::LEDGER_TYPE_PROFIT;

                if ($type !== null && $type !== $reportType) {
                    continue;
                }

                $label = $isLoss ? 'Loss allocation' : 'Profit allocation';
                $description = $label.' '.$allocation->allocation_number.' ('
                    .$allocation->period_start?->toDateString().' to '.$allocation->period_end?->toDateString().')';

                $rows->push($this->ledgerRow(
                    ($isLoss ? 'loss:' : 'profit:').$allocation->id.':'.$allocationRow->partner_id,
                    $allocation->finalized_at?->toDateString() ?? $allocation->period_end?->toDateString(),
                    $description,
                    $allocationRow->partner?->name,
                    $reportType,
                    Money::fromMinor(abs($amountMinor)),
                    $isLoss ? -1 : 1,
                    $allocation->id * 100000 + $allocationRow->partner_id
                ));
            }
        }

        $rows = $rows
            ->filter(fn (array $row): bool => $row['partner'] !== null && $row['partner'] !== '')
            ->sortByDesc(function (array $row): string {
                return ($row['date'] ?? '').'|'.str_pad((string) $row['sortId'], 16, '0', STR_PAD_LEFT).'|'.$row['key'];
            })
            ->values();

        $total = $rows->count();
        $items = $rows->forPage($page, $perPage)->map(function (array $row): array {
            unset($row['sortId'], $row['key']);
            return $row;
        })->all();

        return (new LengthAwarePaginator($items, $total, $perPage, $page))
            ->withPath(request()->url())
            ->withQueryString();
    }

    /**
     * @return array<string, mixed>
     */
    private function ledgerRow(
        string $key,
        ?string $date,
        string $description,
        ?string $partnerName,
        string $type,
        mixed $amount,
        int $sign,
        int $sortId
    ): array {
        return [
            'id' => $key,
            'date' => $date,
            'transaction' => $description,
            'partner' => $partnerName,
            'type' => $type,
            'amount' => Money::fromMinor(Money::toMinor($amount)),
            'sign' => $sign,
            'sortId' => $sortId,
            'key' => $key,
        ];
    }

    /**
     * Customer-wise financial summary (order/revenue basis).
     *
     * @return array<int, array<string, mixed>>
     */
    public function customerSummaries(?string $from, ?string $to): array
    {
        $query = Order::query()
            ->where('payment_status', 'PAID')
            ->where('status', '!=', 'CANCELLED');

        if ($from !== null && $from !== '') {
            $query->whereDate('created_at', '>=', $from);
        }
        if ($to !== null && $to !== '') {
            $query->whereDate('created_at', '<=', $to);
        }

        $rows = $query->select('customer_name', 'customer_phone', 'total_amount', 'id')
            ->get();

        $grouped = [];
        foreach ($rows as $order) {
            $key = trim((string) ($order->customer_phone ?? '')) !== ''
                ? 'P:'.trim((string) $order->customer_phone)
                : 'N:'.trim((string) ($order->customer_name ?? 'Unknown'));

            if (! isset($grouped[$key])) {
                $grouped[$key] = [
                    'customerName' => $order->customer_name ?: 'Unknown',
                    'customerPhone' => $order->customer_phone ?: '',
                    'orderCount' => 0,
                    'recognizedRevenueMinor' => 0,
                ];
            }

            $grouped[$key]['orderCount']++;
            $grouped[$key]['recognizedRevenueMinor'] += Money::toMinor($order->total_amount);
            // Prefer the latest/non-empty name if available
            if (($grouped[$key]['customerName'] === 'Unknown' || $grouped[$key]['customerName'] === '') && $order->customer_name) {
                $grouped[$key]['customerName'] = $order->customer_name;
            }
        }

        $result = array_map(fn (array $row): array => [
            'customerName' => $row['customerName'],
            'customerPhone' => $row['customerPhone'],
            'orderCount' => $row['orderCount'],
            'recognizedRevenue' => Money::fromMinor($row['recognizedRevenueMinor']),
        ], array_values($grouped));

        usort($result, fn ($a, $b) => Money::toMinor($b['recognizedRevenue']) <=> Money::toMinor($a['recognizedRevenue']));

        return $result;
    }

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
    private function netDrawings(array $totals): int
    {
        return $this->netOutflow($totals, FinanceTransaction::CATEGORY_PARTNER_WITHDRAWAL)
            - $this->netInflow($totals, FinanceTransaction::CATEGORY_PARTNER_WITHDRAWAL_RETURN);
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
