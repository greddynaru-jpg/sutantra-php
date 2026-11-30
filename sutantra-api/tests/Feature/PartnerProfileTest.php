<?php

namespace Tests\Feature;

use App\Models\Partner;
use App\Models\ProfitShareRule;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PartnerProfileTest extends TestCase
{
    use RefreshDatabase;

    private function superAdmin(): User
    {
        return User::factory()->create([
            'role' => User::ROLE_SUPER_ADMIN,
            'phone' => fake()->unique()->numerify('9#########'),
        ]);
    }

    public function test_partner_code_is_generated_and_returned_by_finance_api(): void
    {
        $response = $this->actingAs($this->superAdmin(), 'sanctum')
            ->postJson('/api/admin/finance/partners', [
                'name' => 'Partner One',
                'phone' => '9876543410',
            ])->assertCreated();

        $partner = Partner::findOrFail($response->json('data.id'));

        $this->assertMatchesRegularExpression('/^PTN-\d{6}$/', (string) $partner->partner_code);
        $this->assertSame($partner->partner_code, $response->json('data.partner_code'));
    }

    public function test_ownership_is_derived_from_active_profit_share_rule(): void
    {
        $partner = Partner::create([
            'name' => 'Partner Two',
            'status' => Partner::STATUS_ACTIVE,
        ]);

        ProfitShareRule::create([
            'rule_key' => 'PSR-TEST',
            'partner_id' => $partner->id,
            'share_percentage' => 50.00,
            'effective_from' => now()->toDateString(),
            'is_active' => true,
        ]);

        $this->actingAs(User::factory()->create([
            'role' => User::ROLE_ADMIN,
            'phone' => '9876543420',
        ]), 'sanctum')
            ->getJson('/api/admin/finance/partners')
            ->assertOk()
            ->assertJsonPath('data.0.partner_code', $partner->partner_code)
            ->assertJsonPath('data.0.ownership_percentage', '50.00');
    }

    public function test_inactive_rule_is_not_reported_as_current_ownership(): void
    {
        $partner = Partner::create(['name' => 'Partner Three']);

        ProfitShareRule::create([
            'rule_key' => 'PSR-OLD',
            'partner_id' => $partner->id,
            'share_percentage' => 40.00,
            'effective_from' => now()->subYear()->toDateString(),
            'effective_to' => now()->subMonth()->toDateString(),
            'is_active' => true,
        ]);

        $this->actingAs($this->superAdmin(), 'sanctum')
            ->getJson('/api/admin/finance/partners')
            ->assertOk()
            ->assertJsonPath('data.0.ownership_percentage', null);
    }
}
