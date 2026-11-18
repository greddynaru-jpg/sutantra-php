<?php

namespace Database\Seeders;

use App\Models\Partner;
use App\Models\ProfitShareRule;
use App\Services\Finance\FinanceAuditService;
use App\Services\Finance\Money;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Optional idempotent seed for the initial profit split.
 *
 * It does not create partners and does not touch any existing seeder. Partner
 * names come from the database; only the percentage split is configurable via
 * FINANCE_INITIAL_SHARE_PERCENTAGES (default 50,50).
 *
 * Run explicitly after partners exist:
 *   php artisan db:seed --class=FinanceSeeder
 */
class FinanceSeeder extends Seeder
{
    public function run(): void
    {
        $percentages = config('finance.initial_share_percentages', []);

        if (! is_array($percentages) || count($percentages) < 1) {
            $this->command?->warn('FinanceSeeder skipped: no initial share percentages configured.');

            return;
        }

        $minorValues = [];

        foreach ($percentages as $percentage) {
            $minorValues[] = Money::toMinor($percentage);
        }

        if (array_sum($minorValues) !== 10000) {
            $this->command?->warn('FinanceSeeder skipped: initial percentages must total 100.00.');

            return;
        }

        $partners = Partner::query()
            ->where('status', Partner::STATUS_ACTIVE)
            ->orderBy('id')
            ->limit(count($minorValues))
            ->get();

        if ($partners->count() !== count($minorValues)) {
            $this->command?->warn('FinanceSeeder skipped: not enough active partners for the configured split.');

            return;
        }

        $ruleKey = 'INITIAL-'.implode('-', array_map('strval', $percentages));

        if (ProfitShareRule::query()->where('rule_key', $ruleKey)->exists()) {
            $this->command?->info('FinanceSeeder: initial share rule already exists.');

            return;
        }

        $effectiveFrom = (string) config('finance.initial_share_effective_from', '');
        $effectiveFrom = $effectiveFrom !== '' ? $effectiveFrom : now()->toDateString();

        DB::transaction(function () use ($partners, $minorValues, $ruleKey, $effectiveFrom) {
            foreach ($partners as $index => $partner) {
                $rule = ProfitShareRule::create([
                    'rule_key' => $ruleKey,
                    'partner_id' => $partner->id,
                    'share_percentage' => Money::fromMinor($minorValues[$index]),
                    'effective_from' => $effectiveFrom,
                    'effective_to' => null,
                    'is_active' => true,
                ]);

                app(FinanceAuditService::class)->record(
                    'SHARE_RULE_CREATED',
                    'profit_share_rule',
                    $rule->id,
                    null,
                    null,
                    $rule->only([
                        'rule_key', 'partner_id', 'share_percentage',
                        'effective_from', 'effective_to', 'is_active',
                    ]),
                    'Initial profit share seed'
                );
            }
        });

        $this->command?->info('FinanceSeeder: initial profit share rule created.');
    }
}
