<?php

namespace App\Services\Finance;

use App\Models\FinanceAccount;
use App\Models\FinanceTransaction;
use App\Models\Order;
use App\Models\Partner;
use App\Models\PartnerLoan;
use App\Models\ProfitShareRule;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Core finance write service.
 *
 * Every mutation runs in a database transaction and writes a finance audit
 * entry in the same transaction. Calculations use integer minor units so money
 * never passes through floating point arithmetic.
 */
final class FinanceLedgerService
{
    public const ADMIN_CATEGORIES = [
        FinanceTransaction::CATEGORY_REVENUE_RECEIPT,
        FinanceTransaction::CATEGORY_REFUND,
        FinanceTransaction::CATEGORY_CAPITAL_CONTRIBUTION,
        FinanceTransaction::CATEGORY_OPERATING_EXPENSE,
        FinanceTransaction::CATEGORY_PARTNER_REIMBURSEMENT,
        FinanceTransaction::CATEGORY_PARTNER_WITHDRAWAL,
        FinanceTransaction::CATEGORY_PARTNER_LOAN_IN,
        FinanceTransaction::CATEGORY_PARTNER_LOAN_OUT,
        FinanceTransaction::CATEGORY_PARTNER_LOAN_REPAYMENT,
        FinanceTransaction::CATEGORY_ADJUSTMENT,
    ];

    public const SUPER_ADMIN_CATEGORIES = [
        ...self::ADMIN_CATEGORIES,
        FinanceTransaction::CATEGORY_PROFIT_DISTRIBUTION,
    ];

    public const PARTNER_REQUIRED_CATEGORIES = [
        FinanceTransaction::CATEGORY_CAPITAL_CONTRIBUTION,
        FinanceTransaction::CATEGORY_PARTNER_REIMBURSEMENT,
        FinanceTransaction::CATEGORY_PARTNER_WITHDRAWAL,
        FinanceTransaction::CATEGORY_PROFIT_DISTRIBUTION,
        FinanceTransaction::CATEGORY_PARTNER_LOAN_IN,
        FinanceTransaction::CATEGORY_PARTNER_LOAN_OUT,
    ];

    public function __construct(private readonly FinanceAuditService $audit)
    {
    }

    // ── Partner master ────────────────────────────────────────────────

    /**
     * @param  array<string, mixed>  $data
     */
    public function createPartner(array $data, User $actor): Partner
    {
        $data['status'] ??= Partner::STATUS_ACTIVE;
        $data['created_by'] = $actor->id;

        return DB::transaction(function () use ($data, $actor) {
            $partner = Partner::create($data);
            $this->audit->record(
                'PARTNER_CREATED',
                'partner',
                $partner->id,
                $actor,
                null,
                $this->partnerSnapshot($partner)
            );

            return $partner;
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function updatePartner(Partner $partner, array $data, User $actor): Partner
    {
        $before = $this->partnerSnapshot($partner);
        $data['updated_by'] = $actor->id;

        DB::transaction(function () use ($partner, $data, $actor, $before) {
            $partner->update($data);
            $partner->refresh();

            $this->audit->record(
                'PARTNER_UPDATED',
                'partner',
                $partner->id,
                $actor,
                $before,
                $this->partnerSnapshot($partner)
            );
        });

        return $partner;
    }

    // ── Finance accounts ──────────────────────────────────────────────

    /**
     * @param  array<string, mixed>  $data
     */
    public function createAccount(array $data, User $actor): FinanceAccount
    {
        $data['is_active'] = (bool) ($data['is_active'] ?? true);
        $data['opening_balance'] = Money::format($data['opening_balance'] ?? 0);
        $data['created_by'] = $actor->id;

        return DB::transaction(function () use ($data, $actor) {
            $account = FinanceAccount::create($data);
            $this->audit->record(
                'ACCOUNT_CREATED',
                'finance_account',
                $account->id,
                $actor,
                null,
                $this->accountSnapshot($account)
            );

            return $account;
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function updateAccount(FinanceAccount $account, array $data, User $actor): FinanceAccount
    {
        $before = $this->accountSnapshot($account);

        if (array_key_exists('opening_balance', $data)) {
            $data['opening_balance'] = Money::format($data['opening_balance']);
        }

        if (array_key_exists('is_active', $data)) {
            $data['is_active'] = (bool) $data['is_active'];
        }

        $data['updated_by'] = $actor->id;

        DB::transaction(function () use ($account, $data, $actor, $before) {
            $account->update($data);
            $account->refresh();

            $this->audit->record(
                'ACCOUNT_UPDATED',
                'finance_account',
                $account->id,
                $actor,
                $before,
                $this->accountSnapshot($account)
            );
        });

        return $account;
    }

    // ── Ledger transactions ───────────────────────────────────────────

    /**
     * Posts a transaction. Repeating the same client idempotency key returns
     * the original row instead of creating a second ledger entry.
     *
     * @param  array<string, mixed>  $data
     * @return array{transaction: FinanceTransaction, replayed: bool}
     */
    public function createTransaction(array $data, User $actor, bool $isSuperAdmin): array
    {
        $category = strtoupper(trim((string) ($data['category'] ?? '')));
        $allowed = $isSuperAdmin ? self::SUPER_ADMIN_CATEGORIES : self::ADMIN_CATEGORIES;

        if (! in_array($category, $allowed, true)) {
            $this->fail('This role cannot post that transaction category.', 'category');
        }

        $data['category'] = $category;
        $key = $this->idempotencyKey($actor, $data['idempotency_key'] ?? null);

        if ($key !== null) {
            $existing = FinanceTransaction::query()->where('idempotency_key', $key)->first();

            if ($existing !== null) {
                return ['transaction' => $existing, 'replayed' => true];
            }
        }

        $data['idempotency_key'] = $key;

        try {
            $transaction = DB::transaction(function () use ($data, $actor) {
                $this->resolveDirection($data);
                $this->assertPartnerPresent($data);

                $transaction = $this->insertTransaction($data, $actor);
                $this->syncLoanStatus($transaction, $actor);

                return $transaction;
            });
        } catch (UniqueConstraintViolationException $exception) {
            // A concurrent duplicate lost the race against the unique index.
            if ($key !== null) {
                $existing = FinanceTransaction::query()->where('idempotency_key', $key)->first();

                if ($existing !== null) {
                    return ['transaction' => $existing, 'replayed' => true];
                }
            }

            throw $exception;
        }

        return ['transaction' => $transaction, 'replayed' => false];
    }

    /**
     * Creates a compensating reversal row. The original row is retained so
     * the ledger shows both legs of the correction.
     */
    public function reverseTransaction(
        FinanceTransaction $original,
        User $actor,
        string $reason
    ): FinanceTransaction {
        if ($original->category === FinanceTransaction::CATEGORY_REVERSAL) {
            $this->fail('A reversal cannot itself be reversed.', 'transaction');
        }

        // Deterministic key: repeated requests for the same original return the
        // same compensating row, even if the client sends no key of its own.
        $key = 'reverse:'.$original->id;
        $existing = FinanceTransaction::query()->where('idempotency_key', $key)->first();

        if ($existing !== null) {
            return $existing;
        }

        if (FinanceTransaction::query()->where('reversal_of_id', $original->id)->exists()) {
            $this->fail('This transaction has already been reversed.', 'transaction');
        }

        return DB::transaction(function () use ($original, $actor, $reason, $key) {
            if (FinanceTransaction::query()->where('reversal_of_id', $original->id)->exists()) {
                $this->fail('This transaction has already been reversed.', 'transaction');
            }

            $reversal = $this->insertTransaction([
                'account_id' => $original->account_id,
                'partner_id' => $original->partner_id,
                'category' => FinanceTransaction::CATEGORY_REVERSAL,
                'direction' => $original->direction === FinanceTransaction::DIRECTION_DEBIT
                    ? FinanceTransaction::DIRECTION_CREDIT
                    : FinanceTransaction::DIRECTION_DEBIT,
                'amount' => $original->amount,
                'transaction_date' => now()->toDateString(),
                'description' => substr('Reversal of '.$original->transaction_number.': '.$original->description, 0, 255),
                'reference_type' => FinanceTransaction::class,
                'reference_id' => $original->id,
                'reversal_of_id' => $original->id,
                'reversal_reason' => $reason,
                'idempotency_key' => $key,
            ], $actor);

            $this->audit->record(
                'TRANSACTION_REVERSED',
                'finance_transaction',
                $original->id,
                $actor,
                $this->transactionSnapshot($original),
                $this->transactionSnapshot($reversal),
                $reason
            );

            $this->syncLoanStatus($reversal, $actor);

            return $reversal;
        });
    }

    // ── Partner loans ─────────────────────────────────────────────────

    /**
     * @param  array<string, mixed>  $data
     */
    public function createLoan(array $data, User $actor): PartnerLoan
    {
        $direction = strtoupper(trim((string) ($data['direction'] ?? '')));

        if (! in_array($direction, [PartnerLoan::DIRECTION_IN, PartnerLoan::DIRECTION_OUT], true)) {
            $this->fail('Loan direction must be IN or OUT.', 'direction');
        }

        $data['direction'] = $direction;
        $data['principal'] = Money::format($data['principal']);
        $data['created_by'] = $actor->id;

        return DB::transaction(function () use ($data, $actor, $direction) {
            $loan = PartnerLoan::create(array_merge($data, [
                'loan_number' => $this->number('PL'),
                'status' => PartnerLoan::STATUS_OPEN,
            ]));

            $this->audit->record(
                'LOAN_CREATED',
                'partner_loan',
                $loan->id,
                $actor,
                null,
                $this->loanSnapshot($loan)
            );

            // Loan principal is a cash movement, never an operating expense.
            $this->insertTransaction([
                'account_id' => $loan->account_id,
                'partner_id' => $loan->partner_id,
                'category' => $direction === PartnerLoan::DIRECTION_IN
                    ? FinanceTransaction::CATEGORY_PARTNER_LOAN_IN
                    : FinanceTransaction::CATEGORY_PARTNER_LOAN_OUT,
                'direction' => $direction === PartnerLoan::DIRECTION_IN
                    ? FinanceTransaction::DIRECTION_DEBIT
                    : FinanceTransaction::DIRECTION_CREDIT,
                'amount' => $loan->principal,
                'transaction_date' => $loan->started_on?->toDateString() ?? now()->toDateString(),
                'description' => 'Loan '.$loan->loan_number.' principal',
                'reference_type' => PartnerLoan::class,
                'reference_id' => $loan->id,
            ], $actor);

            return $loan;
        });
    }

    public function loanOutstandingMinor(PartnerLoan $loan, ?string $asOf = null): int
    {
        if ($asOf !== null && $asOf !== ''
            && $loan->started_on !== null
            && $loan->started_on->toDateString() > $asOf) {
            return 0;
        }

        $principal = Money::toMinor($loan->principal);
        $cashSign = $loan->direction === PartnerLoan::DIRECTION_IN ? -1 : 1;
        $movement = 0;

        $repaymentQuery = FinanceTransaction::query()
            ->where('reference_type', PartnerLoan::class)
            ->where('reference_id', $loan->id)
            ->where('category', FinanceTransaction::CATEGORY_PARTNER_LOAN_REPAYMENT);

        if ($asOf !== null && $asOf !== '') {
            $repaymentQuery->whereDate('transaction_date', '<=', $asOf);
        }

        $repaymentIds = $repaymentQuery->pluck('id')->all();

        $rowsQuery = FinanceTransaction::query()
            ->where('status', FinanceTransaction::STATUS_POSTED)
            ->where(function ($query) use ($loan, $repaymentIds) {
                $query->where(function ($q) use ($loan) {
                    $q->where('reference_type', PartnerLoan::class)
                        ->where('reference_id', $loan->id)
                        ->where('category', FinanceTransaction::CATEGORY_PARTNER_LOAN_REPAYMENT);
                })->orWhereIn('reversal_of_id', $repaymentIds);
            });

        if ($asOf !== null && $asOf !== '') {
            $rowsQuery->whereDate('transaction_date', '<=', $asOf);
        }

        foreach ($rowsQuery->get(['direction', 'amount']) as $row) {
            $signed = $row->direction === FinanceTransaction::DIRECTION_DEBIT
                ? Money::toMinor($row->amount)
                : -Money::toMinor($row->amount);

            $movement += $cashSign * $signed;
        }

        return max(0, $principal - $movement);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function loanSummaries(): array
    {
        return PartnerLoan::query()
            ->with('partner:id,name')
            ->orderByDesc('id')
            ->get()
            ->map(fn (PartnerLoan $loan) => [
                'id' => $loan->id,
                'loanNumber' => $loan->loan_number,
                'partnerId' => $loan->partner_id,
                'partnerName' => $loan->partner?->name,
                'direction' => $loan->direction,
                'principal' => Money::fromMinor(Money::toMinor($loan->principal)),
                'outstandingPrincipal' => Money::fromMinor($this->loanOutstandingMinor($loan)),
                'status' => $loan->status,
                'startedOn' => $loan->started_on?->toDateString(),
                'dueOn' => $loan->due_on?->toDateString(),
            ])
            ->all();
    }

    // ── Profit share rules ────────────────────────────────────────────

    /**
     * Creates one effective-dated rule row per partner. The complete set is
     * committed only when every partner is active, unique and the percentages
     * add up to exactly 100.00.
     *
     * @param  array<string, mixed>  $data
     * @return \Illuminate\Support\Collection<int, ProfitShareRule>
     */
    public function createShareRules(array $data, User $actor)
    {
        $items = $data['partners'] ?? [];
        $effectiveFrom = (string) ($data['effective_from'] ?? '');
        $effectiveTo = ($data['effective_to'] ?? null) ? (string) $data['effective_to'] : null;

        if (! is_array($items) || count($items) < 1) {
            $this->fail('At least one partner share is required.', 'partners');
        }

        if ($effectiveFrom === '') {
            $this->fail('An effective start date is required.', 'effective_from');
        }

        if ($effectiveTo !== null && $effectiveTo < $effectiveFrom) {
            $this->fail('The effective end date cannot precede the start date.', 'effective_to');
        }

        $partnerIds = [];
        $normalized = [];
        $total = 0;

        foreach ($items as $item) {
            $partnerId = (int) ($item['partner_id'] ?? 0);
            $percentage = Money::toMinor($item['share_percentage'] ?? 0);

            if ($partnerId <= 0) {
                $this->fail('Each share must reference a partner.', 'partners');
            }

            if (isset($partnerIds[$partnerId])) {
                $this->fail('A partner cannot appear twice in the same rule set.', 'partners');
            }

            $partner = Partner::query()->find($partnerId);

            if ($partner === null || $partner->status !== Partner::STATUS_ACTIVE) {
                $this->fail('Every partner in a share rule must be active.', 'partners');
            }

            if ($percentage <= 0) {
                $this->fail('Each share percentage must be greater than zero.', 'partners');
            }

            $partnerIds[$partnerId] = true;
            $total += $percentage;
            $normalized[] = [
                'partner_id' => $partnerId,
                'share_percentage' => Money::fromMinor($percentage),
            ];
        }

        if ($total !== 10000) {
            $this->fail('Share percentages must total exactly 100.00.', 'partners');
        }

        $ruleKey = trim((string) ($data['rule_key'] ?? ''));
        $ruleKey = $ruleKey !== '' ? strtoupper($ruleKey) : $this->number('PSR');

        if (ProfitShareRule::query()->where('rule_key', $ruleKey)->exists()) {
            $this->fail('That rule key is already in use.', 'rule_key');
        }

        $overlap = ProfitShareRule::query()
            ->whereIn('partner_id', array_keys($partnerIds))
            ->where('is_active', true)
            ->whereDate('effective_from', '<=', $effectiveTo ?? '9999-12-31')
            ->where(function ($query) use ($effectiveFrom) {
                $query->whereNull('effective_to')
                    ->orWhereDate('effective_to', '>=', $effectiveFrom);
            })
            ->exists();

        if ($overlap) {
            $this->fail('An active share rule already covers one of these partners for that period.', 'effective_from');
        }

        return DB::transaction(function () use ($normalized, $ruleKey, $effectiveFrom, $effectiveTo, $actor) {
            $rules = collect();

            foreach ($normalized as $item) {
                $rule = ProfitShareRule::create(array_merge($item, [
                    'rule_key' => $ruleKey,
                    'effective_from' => $effectiveFrom,
                    'effective_to' => $effectiveTo,
                    'is_active' => true,
                    'created_by' => $actor->id,
                ]));

                $rule->load('partner:id,name');
                $this->audit->record(
                    'SHARE_RULE_CREATED',
                    'profit_share_rule',
                    $rule->id,
                    $actor,
                    null,
                    $this->shareRuleSnapshot($rule)
                );

                $rules->push($rule);
            }

            return $rules;
        });
    }

    public function retireShareRuleSet(string $ruleKey, User $actor, string $effectiveTo): int
    {
        $rules = ProfitShareRule::query()
            ->where('rule_key', $ruleKey)
            ->where('is_active', true)
            ->get();

        if ($rules->isEmpty()) {
            $this->fail('No active share rule was found for that key.', 'rule_key');
        }

        $earliest = (string) $rules->min('effective_from');

        if ($effectiveTo < $earliest) {
            $this->fail('The end date cannot precede the rule start date.', 'effective_to');
        }

        DB::transaction(function () use ($rules, $actor, $effectiveTo) {
            foreach ($rules as $rule) {
                $before = $this->shareRuleSnapshot($rule);
                $rule->update([
                    'effective_to' => $effectiveTo,
                    'is_active' => false,
                ]);
                $rule->refresh();

                $this->audit->record(
                    'SHARE_RULE_RETIRED',
                    'profit_share_rule',
                    $rule->id,
                    $actor,
                    $before,
                    $this->shareRuleSnapshot($rule)
                );
            }
        });

        return $rules->count();
    }

    // ── Read helpers ──────────────────────────────────────────────────

    public function accountBalanceMinor(FinanceAccount $account): int
    {
        return $this->accountBalanceMinorAt($account);
    }

    /**
     * Account balance using only posted transactions up to an optional date.
     * Opening balances are always included; callers decide whether an account
     * existed yet when reporting an historical position.
     */
    public function accountBalanceMinorAt(FinanceAccount $account, ?string $asOf = null): int
    {
        $balance = Money::toMinor($account->opening_balance);
        $query = $account->transactions()->where('status', FinanceTransaction::STATUS_POSTED);

        if ($asOf !== null && $asOf !== '') {
            $query->whereDate('transaction_date', '<=', $asOf);
        }

        foreach ($query->get(['direction', 'amount']) as $transaction) {
            $amount = Money::toMinor($transaction->amount);
            $balance += $transaction->direction === FinanceTransaction::DIRECTION_DEBIT ? $amount : -$amount;
        }

        return $balance;
    }

    /**
     * @return array<string, array{inflow: int, outflow: int}>
     */
    public function categoryTotalsMinor(?string $from = null, ?string $to = null, ?int $partnerId = null): array
    {
        $query = FinanceTransaction::query()
            ->where('status', FinanceTransaction::STATUS_POSTED);

        if ($partnerId !== null) {
            $query->where('partner_id', $partnerId);
        }

        if ($from !== null && $from !== '') {
            $query->whereDate('transaction_date', '>=', $from);
        }

        if ($to !== null && $to !== '') {
            $query->whereDate('transaction_date', '<=', $to);
        }

        $totals = [];

        $originalCategories = [];

        foreach ($query->get(['category', 'direction', 'amount', 'reversal_of_id']) as $transaction) {
            $category = $transaction->category;

            // A reversal is stored with its own category for traceability, but
            // it must net against the category it corrects in reports.
            if ($category === FinanceTransaction::CATEGORY_REVERSAL && $transaction->reversal_of_id !== null) {
                if (! array_key_exists($transaction->reversal_of_id, $originalCategories)) {
                    $original = FinanceTransaction::query()
                        ->whereKey($transaction->reversal_of_id)
                        ->value('category');
                    $originalCategories[$transaction->reversal_of_id] = $original;
                }

                $category = $originalCategories[$transaction->reversal_of_id]
                    ?? FinanceTransaction::CATEGORY_ADJUSTMENT;
            }

            $totals[$category] ??= ['inflow' => 0, 'outflow' => 0];
            $amount = Money::toMinor($transaction->amount);

            if ($transaction->direction === FinanceTransaction::DIRECTION_DEBIT) {
                $totals[$category]['inflow'] += $amount;
            } else {
                $totals[$category]['outflow'] += $amount;
            }
        }

        return $totals;
    }

    /**
     * Realized revenue uses the same basis as the existing admin analytics:
     * paid and not cancelled. Unpaid and refunded orders are excluded.
     * Optional dates restrict the figure to a reporting period.
     */
    public function recognizedRevenueMinor(?string $from = null, ?string $to = null): int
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

        $total = 0;

        $query->select('id', 'total_amount')
            ->chunkById(500, function ($orders) use (&$total) {
                foreach ($orders as $order) {
                    $total += Money::toMinor($order->total_amount);
                }
            });

        return $total;
    }

    // ── Internal helpers ──────────────────────────────────────────────

    /**
     * @param  array<string, mixed>  $data
     */
    private function resolveDirection(array &$data): void
    {
        $loan = null;
        $loanId = (int) ($data['loan_id'] ?? 0);
        $category = $data['category'];

        if ($loanId > 0) {
            $loan = PartnerLoan::query()->find($loanId);

            if ($loan === null) {
                $this->fail('The linked loan does not exist.', 'loan_id');
            }
        }

        switch ($category) {
            case FinanceTransaction::CATEGORY_REVENUE_RECEIPT:
            case FinanceTransaction::CATEGORY_CAPITAL_CONTRIBUTION:
            case FinanceTransaction::CATEGORY_PARTNER_LOAN_IN:
                $data['direction'] = FinanceTransaction::DIRECTION_DEBIT;
                break;

            case FinanceTransaction::CATEGORY_REFUND:
            case FinanceTransaction::CATEGORY_OPERATING_EXPENSE:
            case FinanceTransaction::CATEGORY_PARTNER_REIMBURSEMENT:
            case FinanceTransaction::CATEGORY_PARTNER_WITHDRAWAL:
            case FinanceTransaction::CATEGORY_PROFIT_DISTRIBUTION:
            case FinanceTransaction::CATEGORY_PARTNER_LOAN_OUT:
                $data['direction'] = FinanceTransaction::DIRECTION_CREDIT;
                break;

            case FinanceTransaction::CATEGORY_PARTNER_LOAN_REPAYMENT:
                if ($loan === null) {
                    $this->fail('A loan is required for a loan repayment.', 'loan_id');
                }

                $data['direction'] = $loan->direction === PartnerLoan::DIRECTION_IN
                    ? FinanceTransaction::DIRECTION_CREDIT
                    : FinanceTransaction::DIRECTION_DEBIT;
                break;

            case FinanceTransaction::CATEGORY_ADJUSTMENT:
                $direction = strtoupper(trim((string) ($data['direction'] ?? '')));

                if (! in_array($direction, [
                    FinanceTransaction::DIRECTION_DEBIT,
                    FinanceTransaction::DIRECTION_CREDIT,
                ], true)) {
                    $this->fail('Adjustments require a DEBIT or CREDIT direction.', 'direction');
                }

                $data['direction'] = $direction;
                break;

            default:
                $this->fail('Unsupported transaction category.', 'category');
        }

        if ($loan !== null) {
            $data['reference_type'] = PartnerLoan::class;
            $data['reference_id'] = $loan->id;
        }

        unset($data['loan_id']);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function assertPartnerPresent(array $data): void
    {
        if (! in_array($data['category'], self::PARTNER_REQUIRED_CATEGORIES, true)) {
            return;
        }

        if ((int) ($data['partner_id'] ?? 0) <= 0) {
            $this->fail('A partner is required for this transaction category.', 'partner_id');
        }
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function insertTransaction(array $data, User $actor): FinanceTransaction
    {
        $data['transaction_number'] = $this->number('FT');
        $data['amount'] = Money::format($data['amount']);
        $data['transaction_date'] = ($data['transaction_date'] ?? null) ?: now()->toDateString();
        $data['status'] = FinanceTransaction::STATUS_POSTED;
        $data['created_by'] = $actor->id;

        $transaction = FinanceTransaction::create($data);

        $this->audit->record(
            'TRANSACTION_POSTED',
            'finance_transaction',
            $transaction->id,
            $actor,
            null,
            $this->transactionSnapshot($transaction)
        );

        return $transaction;
    }

    private function syncLoanStatus(FinanceTransaction $transaction, User $actor): void
    {
        if ($transaction->category !== FinanceTransaction::CATEGORY_PARTNER_LOAN_REPAYMENT
            || $transaction->reference_type !== PartnerLoan::class) {
            return;
        }

        $loan = PartnerLoan::query()->find($transaction->reference_id);

        if ($loan === null || $loan->status === PartnerLoan::STATUS_CLOSED) {
            return;
        }

        if ($this->loanOutstandingMinor($loan) !== 0) {
            return;
        }

        $before = $this->loanSnapshot($loan);
        $loan->update(['status' => PartnerLoan::STATUS_CLOSED]);
        $loan->refresh();

        $this->audit->record(
            'LOAN_CLOSED',
            'partner_loan',
            $loan->id,
            $actor,
            $before,
            $this->loanSnapshot($loan)
        );
    }

    private function idempotencyKey(User $actor, ?string $key, ?string $scope = null): ?string
    {
        if ($key === null || trim($key) === '') {
            return null;
        }

        $key = trim($key);

        return $scope !== null
            ? $scope.':'.$key
            : $actor->id.':'.$key;
    }

    private function number(string $prefix): string
    {
        $now = CarbonImmutable::now('Asia/Kolkata');

        return $prefix.$now->format('ymd').$now->format('His').strtoupper(bin2hex(random_bytes(2)));
    }

    private function fail(string $message, string $field): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }

    /**
     * @return array<string, mixed>
     */
    private function partnerSnapshot(Partner $partner): array
    {
        return $partner->only([
            'name', 'user_id', 'phone', 'email', 'status', 'joined_on', 'notes',
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function accountSnapshot(FinanceAccount $account): array
    {
        return $account->only([
            'name', 'type', 'account_number_last4', 'ifsc', 'opening_balance',
            'currency', 'is_active',
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function transactionSnapshot(FinanceTransaction $transaction): array
    {
        return $transaction->only([
            'transaction_number', 'account_id', 'partner_id', 'category', 'direction',
            'amount', 'transaction_date', 'description', 'reference_type', 'reference_id',
            'status', 'reversal_of_id', 'reversal_reason',
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function loanSnapshot(PartnerLoan $loan): array
    {
        return $loan->only([
            'loan_number', 'partner_id', 'account_id', 'direction', 'principal',
            'interest_rate', 'started_on', 'due_on', 'status', 'reference',
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function shareRuleSnapshot(ProfitShareRule $rule): array
    {
        return $rule->only([
            'rule_key', 'partner_id', 'share_percentage', 'effective_from',
            'effective_to', 'is_active',
        ]);
    }
}
