<?php

namespace App\Services\Finance;

use App\Models\FinanceTestingSetting;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * TEMPORARY central configuration for Partner Expenses testing.
 *
 * Permanent financial logic reads this only through the narrow isTesting() /
 * whatsappEnabled() gates. Deleting this service and those gates restores the
 * normal production-only workflow without touching posted accounting history.
 */
final class FinanceTestingSettingService
{
    public function __construct(private readonly FinanceAuditService $audit)
    {
    }

    public function current(): FinanceTestingSetting
    {
        return FinanceTestingSetting::query()->firstOrCreate([], [
            'environment' => FinanceTestingSetting::ENV_PRODUCTION,
            'whatsapp_enabled' => true,
        ]);
    }

    public function isTesting(): bool
    {
        return $this->current()->environment === FinanceTestingSetting::ENV_TESTING;
    }

    public function whatsappEnabled(): bool
    {
        return $this->current()->whatsapp_enabled === true;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function update(array $data, User $actor): FinanceTestingSetting
    {
        return DB::transaction(function () use ($data, $actor): FinanceTestingSetting {
            $setting = $this->current();
            $before = $this->snapshot($setting);

            $setting->update([
                'environment' => $data['environment'],
                'whatsapp_enabled' => (bool) $data['whatsapp_enabled'],
            ]);

            $this->audit->record(
                'FINANCE_TESTING_SETTINGS_UPDATED',
                'finance_testing_setting',
                $setting->id,
                $actor,
                $before,
                $this->snapshot($setting),
                $data['reason'] ?? null
            );

            return $setting;
        });
    }

    /**
     * @return array<string, mixed>
     */
    public function payload(FinanceTestingSetting $setting): array
    {
        return [
            'environment' => $setting->environment,
            'isTesting' => $setting->environment === FinanceTestingSetting::ENV_TESTING,
            'whatsappEnabled' => $setting->whatsapp_enabled === true,
            'updatedAt' => $setting->updated_at?->toISOString(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function snapshot(FinanceTestingSetting $setting): array
    {
        return [
            'environment' => $setting->environment,
            'whatsapp_enabled' => $setting->whatsapp_enabled,
        ];
    }
}
