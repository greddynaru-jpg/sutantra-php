<?php

namespace App\Services\Finance;

use App\Models\FinanceAccount;
use App\Models\FinanceTransaction;
use App\Models\Partner;
use App\Models\ProfitAllocation;
use App\Models\ProfitAllocationPartner;
use App\Models\ProfitShareRule;
use App\Models\User;
use App\Support\IndianFormat;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Closed-period profit allocation and distribution.
 *
 * A draft allocation freezes the recognized paid revenue, recorded operating
 * expenses, operating profit and the effective partner share split for a
 * period. Finalizing it posts one PROFIT_DISTRIBUTION ledger row per partner;
 * reversing it posts compensating rows. All money is handled in integer minor
 * units so the per-partner amounts always add up exactly to the profit.
 */
final class FinanceProfitService
{
    public function __construct(
        private readonly FinanceLedgerService $ledger,
        private readonly FinanceAuditService $audit
    ) {
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function createAllocation(array $data, User $actor): ProfitAllocation
    {
        $from = (string) $data['period_start'];
        $to = (string) $data['period_end'];

        if ($from > $to) {
            $this->fail('The period end date cannot precede the start date.', 'period_end');
        }

        $reversalOfId = (int) ($data['reversal_of_id'] ?? 0);

        if ($reversalOfId > 0) {
            $original = ProfitAllocation::query()->find($reversalOfId);

            if ($original === null || $original->status !== ProfitAllocation::STATUS_REVERSED) {
                $this->fail('A correction can only reference a reversed allocation.', 'reversal_of_id');
            }
        }

        $this->assertPeriodFree($from, $to);

        $revenueMinor = $this->ledger->recognizedRevenueMinor($from, $to);
        $totals = $this->ledger->categoryTotalsMinor($from, $to);
        $expensesMinor = $this->netOutflow($totals, FinanceTransaction::CATEGORY_OPERATING_EXPENSE)
            + $this->netOutflow($totals, FinanceTransaction::CATEGORY_PARTNER_REIMBURSEMENT)
            + $this->ledger->recognizedPartnerExpenseMinor($from, $to);
        $profitMinor = $revenueMinor - $expensesMinor;

        if ($profitMinor <= 0) {
            $this->fail('Operating profit for this period must be greater than zero to allocate.', 'period');
        }

        $rules = $this->resolveRules($from, $to);
        $rows = $this->allocate($profitMinor, $rules);

        return DB::transaction(function () use (
            $from,
            $to,
            $revenueMinor,
            $expensesMinor,
            $profitMinor,
            $rules,
            $rows,
            $data,
            $reversalOfId,
            $actor
        ) {
            // Recheck inside the write transaction so two concurrent requests
            // cannot both claim the same reporting period.
            $this->assertPeriodFree($from, $to);

            $allocation = ProfitAllocation::create([
                'allocation_number' => $this->number('PA'),
                'period_start' => $from,
                'period_end' => $to,
                'recognized_revenue' => Money::fromMinor($revenueMinor),
                'recorded_operating_expenses' => Money::fromMinor($expensesMinor),
                'operating_profit' => Money::fromMinor($profitMinor),
                'rule_key' => $rules->first()->rule_key,
                'status' => ProfitAllocation::STATUS_DRAFT,
                'notes' => $data['notes'] ?? null,
                'reversal_of_id' => $reversalOfId > 0 ? $reversalOfId : null,
                'created_by' => $actor->id,
            ]);

            foreach ($rows as $row) {
                ProfitAllocationPartner::create(array_merge($row, [
                    'profit_allocation_id' => $allocation->id,
                ]));
            }

            $this->audit->record(
                'ALLOCATION_CREATED',
                'profit_allocation',
                $allocation->id,
                $actor,
                null,
                $this->snapshot($allocation)
            );

            return $allocation->load('partners.partner:id,name');
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function finalizeAllocation(ProfitAllocation $allocation, array $data, User $actor): ProfitAllocation
    {
        $accountId = (int) ($data['account_id'] ?? 0);

        if ($accountId <= 0 || FinanceAccount::query()->whereKey($accountId)->doesntExist()) {
            $this->fail('A distribution account is required.', 'account_id');
        }

        $before = $this->snapshot($allocation);

        return DB::transaction(function () use ($allocation, $accountId, $actor, $before) {
            $locked = ProfitAllocation::query()->whereKey($allocation->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== ProfitAllocation::STATUS_DRAFT) {
                $this->fail('Only a draft allocation can be finalized.', 'allocation');
            }

            $locked->load('partners');

            foreach ($locked->partners as $row) {
                $result = $this->ledger->createTransaction([
                    'account_id' => $accountId,
                    'partner_id' => $row->partner_id,
                    'category' => FinanceTransaction::CATEGORY_PROFIT_DISTRIBUTION,
                    'amount' => $row->allocated_amount,
                    'transaction_date' => IndianFormat::todayIso(),
                    'description' => substr(
                        'Profit distribution '.$locked->allocation_number.' ('
                            .$locked->period_start->toDateString().' to '.$locked->period_end->toDateString().')',
                        0,
                        255
                    ),
                    'reference_type' => ProfitAllocation::class,
                    'reference_id' => $locked->id,
                    'idempotency_key' => 'profit-dist:'.$locked->id.':'.$row->partner_id,
                ], $actor, true);

                $row->update(['distribution_transaction_id' => $result['transaction']->id]);
            }

            $locked->update([
                'status' => ProfitAllocation::STATUS_FINALIZED,
                'distribution_account_id' => $accountId,
                'finalized_by' => $actor->id,
                'finalized_at' => now(),
            ]);
            $locked->refresh();

            $this->audit->record(
                'ALLOCATION_FINALIZED',
                'profit_allocation',
                $locked->id,
                $actor,
                $before,
                $this->snapshot($locked)
            );

            return $locked->load([
                'partners.partner:id,name',
                'partners.distributionTransaction:id,transaction_number',
                'distributionAccount:id,name',
            ]);
        });
    }

    public function reverseAllocation(
        ProfitAllocation $allocation,
        User $actor,
        string $reason
    ): ProfitAllocation {
        $before = $this->snapshot($allocation);

        return DB::transaction(function () use ($allocation, $actor, $reason, $before) {
            $locked = ProfitAllocation::query()->whereKey($allocation->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== ProfitAllocation::STATUS_FINALIZED) {
                $this->fail('Only a finalized allocation can be reversed.', 'allocation');
            }

            $locked->load('partners');

            foreach ($locked->partners as $row) {
                if ($row->distribution_transaction_id === null) {
                    continue;
                }

                $transaction = FinanceTransaction::query()->find($row->distribution_transaction_id);

                if ($transaction !== null) {
                    $this->ledger->reverseTransaction($transaction, $actor, $reason);
                }
            }

            $locked->update([
                'status' => ProfitAllocation::STATUS_REVERSED,
                'reversal_reason' => $reason,
                'reversed_by' => $actor->id,
                'reversed_at' => now(),
            ]);
            $locked->refresh();

            $this->audit->record(
                'ALLOCATION_REVERSED',
                'profit_allocation',
                $locked->id,
                $actor,
                $before,
                $this->snapshot($locked),
                $reason
            );

            return $locked->load(['partners.partner:id,name', 'corrections']);
        });
    }

    public function deleteDraft(ProfitAllocation $allocation, User $actor): void
    {
        $before = $this->snapshot($allocation);

        DB::transaction(function () use ($allocation, $actor, $before) {
            $locked = ProfitAllocation::query()->whereKey($allocation->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== ProfitAllocation::STATUS_DRAFT) {
                $this->fail('Only a draft allocation can be deleted.', 'allocation');
            }

            $locked->partners()->delete();
            $locked->delete();

            $this->audit->record(
                'ALLOCATION_DELETED',
                'profit_allocation',
                $locked->id,
                $actor,
                $before,
                null
            );
        });
    }

    // ── Internal helpers ──────────────────────────────────────────────

    private function assertPeriodFree(string $from, string $to): void
    {
        $overlap = ProfitAllocation::query()
            ->whereIn('status', [
                ProfitAllocation::STATUS_DRAFT,
                ProfitAllocation::STATUS_FINALIZED,
            ])
            ->whereDate('period_start', '<=', $to)
            ->whereDate('period_end', '>=', $from)
            ->exists();

        if ($overlap) {
            $this->fail('An active allocation already covers part of this period.', 'period');
        }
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
     * Finds the effective-dated rule set covering the whole period and validates
     * it before any money is allocated.
     *
     * @return EloquentCollection<int, ProfitShareRule>
     */
    private function resolveRules(string $from, string $to): EloquentCollection
    {
        $candidate = ProfitShareRule::query()
            ->where('is_active', true)
            ->whereDate('effective_from', '<=', $from)
            ->where(function ($query) use ($to) {
                $query->whereNull('effective_to')
                    ->orWhereDate('effective_to', '>=', $to);
            })
            ->orderByDesc('effective_from')
            ->first();

        if ($candidate === null) {
            $this->fail('No active profit share rule covers the entire selected period.', 'period');
        }

        $rules = ProfitShareRule::query()
            ->where('rule_key', $candidate->rule_key)
            ->where('is_active', true)
            ->with('partner:id,name,status')
            ->orderBy('partner_id')
            ->get();

        if ($rules->isEmpty()) {
            $this->fail('No active profit share rule covers the entire selected period.', 'period');
        }

        $total = 0;

        foreach ($rules as $rule) {
            if ($rule->effective_from === null || $rule->effective_from->toDateString() > $from) {
                $this->fail('The applied profit share rule does not cover the selected period.', 'period');
            }

            if ($rule->effective_to !== null && $rule->effective_to->toDateString() < $to) {
                $this->fail('The applied profit share rule does not cover the selected period.', 'period');
            }

            if ($rule->partner === null || $rule->partner->status !== Partner::STATUS_ACTIVE) {
                $this->fail('Every partner in the applied share rule must be active.', 'period');
            }

            $total += Money::toMinor($rule->share_percentage);
        }

        if ($total !== 10000) {
            $this->fail('The applied profit share rule must total exactly 100.00.', 'period');
        }

        return $rules;
    }

    /**
     * Splits profit using integer minor units. The largest-remainder step hands
     * any rounding remainder to the partners with the biggest fractional share,
     * so the allocated amounts always sum to the recorded profit exactly.
     *
     * @param  EloquentCollection<int, ProfitShareRule>  $rules
     * @return array<int, array<string, mixed>>
     */
    private function allocate(int $profitMinor, EloquentCollection $rules): array
    {
        $working = [];
        $allocated = 0;

        foreach ($rules as $rule) {
            $percentageMinor = Money::toMinor($rule->share_percentage);
            $exact = $profitMinor * $percentageMinor;
            $whole = intdiv($exact, 10000);

            $working[] = [
                'partner_id' => $rule->partner_id,
                'share_percentage' => $rule->share_percentage,
                'minor' => $whole,
                'remainder' => $exact % 10000,
            ];
            $allocated += $whole;
        }

        $short = $profitMinor - $allocated;

        usort($working, static function (array $a, array $b): int {
            if ($a['remainder'] === $b['remainder']) {
                return $a['partner_id'] <=> $b['partner_id'];
            }

            return $a['remainder'] > $b['remainder'] ? -1 : 1;
        });

        for ($index = 0; $index < $short; $index++) {
            $working[$index]['minor']++;
        }

        usort($working, static fn (array $a, array $b): int => $a['partner_id'] <=> $b['partner_id']);

        return array_map(static fn (array $row): array => [
            'partner_id' => $row['partner_id'],
            'share_percentage' => $row['share_percentage'],
            'allocated_amount' => Money::fromMinor($row['minor']),
        ], $working);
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
    private function snapshot(ProfitAllocation $allocation): array
    {
        return $allocation->only([
            'allocation_number', 'period_start', 'period_end',
            'recognized_revenue', 'recorded_operating_expenses', 'operating_profit',
            'rule_key', 'status', 'distribution_account_id', 'notes',
            'reversal_of_id', 'reversal_reason',
            'created_by', 'finalized_by', 'finalized_at', 'reversed_by', 'reversed_at',
        ]);
    }
}
