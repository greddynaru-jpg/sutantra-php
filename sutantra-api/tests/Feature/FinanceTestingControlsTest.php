<?php

namespace Tests\Feature;

use App\Models\FinanceAuditLog;
use App\Models\FinanceTestingSetting;
use App\Models\FinanceTransaction;
use App\Models\Partner;
use App\Models\PartnerExpense;
use App\Models\PartnerExpenseAction;
use App\Models\Scopes\ExcludeTestFinanceTransactions;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * TEMPORARY controls for validating the Partner Expenses workflow.
 *
 * Production dual approval and WhatsApp delivery remain the permanent rules;
 * these tests prove the temporary gates cannot leak test activity into
 * production balances, reports or partner identities.
 */
class FinanceTestingControlsTest extends TestCase
{
    use RefreshDatabase;

    private int $sequence = 0;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('services.whatsapp.service_url', 'https://example.test');
        config()->set('services.whatsapp.api_key', 'test-key');
        config()->set('services.whatsapp.phone_number_id', '1234567890');
        config()->set('app.frontend_url', 'https://app.example.test');

        Http::fake([
            '*' => Http::response(['messages' => [['id' => 'wamid-'.Str::uuid()]]], 200),
        ]);
    }

    private function superAdmin(): User
    {
        return User::factory()->create(['role' => User::ROLE_SUPER_ADMIN]);
    }

    /**
     * @return array{0: Partner, 1: User}
     */
    private function partnerUser(string $name): array
    {
        $this->sequence++;
        $phone = '9'.str_pad((string) (70000000 + $this->sequence), 9, '0', STR_PAD_LEFT);
        $user = User::factory()->create([
            'role' => User::ROLE_ADMIN,
            'name' => $name.' User',
            'phone' => $phone,
        ]);
        $partner = Partner::create([
            'name' => $name,
            'partner_code' => 'PTN-'.str_pad((string) $this->sequence, 6, '0', STR_PAD_LEFT),
            'user_id' => null,
            'phone' => $phone,
            'status' => Partner::STATUS_ACTIVE,
        ]);

        return [$partner, $user];
    }

    private function settings(string $environment, bool $whatsapp): FinanceTestingSetting
    {
        return FinanceTestingSetting::create([
            'environment' => $environment,
            'whatsapp_enabled' => $whatsapp,
        ]);
    }

    private function submit(User $actor): PartnerExpense
    {
        $response = $this->actingAs($actor, 'sanctum')->postJson('/api/admin/finance/partner-expenses', [
            'expense_category' => 'Business Travel',
            'payment_mode' => 'CASH',
            'amount' => '250.00',
            'expense_date' => '2026-11-20',
            'description' => 'Testing workflow expense',
        ])->assertCreated();

        return PartnerExpense::query()->findOrFail($response->json('data.id'));
    }

    public function test_testing_disabled_allows_self_approval_without_whatsapp(): void
    {
        $this->settings(FinanceTestingSetting::ENV_TESTING, false);
        [$submitter, $actor] = $this->partnerUser('Sunita');
        $this->partnerUser('Sushma');

        $expense = $this->submit($actor);

        $response = $this->actingAs($actor, 'sanctum')->postJson(
            "/api/admin/finance/partner-expenses/{$expense->id}/approve",
            ['comment' => 'Testing self approval']
        )->assertOk();

        Http::assertNothingSent();
        $this->assertTrue((bool) $response->json('data.isTest'));
        $this->assertSame(PartnerExpense::APPROVAL_MODE_TESTING_SELF, $response->json('data.approvalMode'));
        $this->assertSame('Sushma', $response->json('data.expectedApproverName'));

        $expense->refresh();
        $this->assertTrue((bool) $expense->is_test);
        $this->assertSame(PartnerExpense::POSTING_POSTED, $expense->posting_status);

        $action = PartnerExpenseAction::query()
            ->where('entity_id', $expense->id)
            ->where('action', 'APPROVED')
            ->firstOrFail();
        $this->assertSame((int) $actor->id, (int) $action->actor_id);
        $this->assertSame((int) $submitter->id, (int) $action->actor_partner_id);
        $this->assertTrue($action->meta['test_mode']);
        $this->assertSame($actor->name, $action->meta['actor_name']);
        $this->assertSame($submitter->name, $action->meta['approver_name']);
    }

    public function test_testing_enabled_allows_self_approval_and_sends_whatsapp(): void
    {
        $this->settings(FinanceTestingSetting::ENV_TESTING, true);
        [, $actor] = $this->partnerUser('Sunita');
        $this->partnerUser('Sushma');

        $expense = $this->submit($actor);
        Http::assertSentCount(1);

        $this->actingAs($actor, 'sanctum')->postJson(
            "/api/admin/finance/partner-expenses/{$expense->id}/approve"
        )->assertOk();

        Http::assertSentCount(1);
        $this->assertTrue((bool) $expense->fresh()->is_test);
    }

    public function test_production_disabled_enforces_dual_approval_and_sends_no_whatsapp(): void
    {
        $this->settings(FinanceTestingSetting::ENV_PRODUCTION, false);
        [, $submitter] = $this->partnerUser('Sunita');
        [, $other] = $this->partnerUser('Sushma');

        $expense = $this->submit($submitter);
        Http::assertNothingSent();

        $this->actingAs($submitter, 'sanctum')->postJson(
            "/api/admin/finance/partner-expenses/{$expense->id}/approve"
        )->assertStatus(422);

        $this->actingAs($other, 'sanctum')->postJson(
            "/api/admin/finance/partner-expenses/{$expense->id}/approve"
        )->assertOk();

        Http::assertNothingSent();
        $expense->refresh();
        $this->assertFalse((bool) $expense->is_test);
        $approvedAction = PartnerExpenseAction::query()
            ->where('entity_id', $expense->id)
            ->where('action', 'APPROVED')
            ->firstOrFail();
        $this->assertSame(PartnerExpense::APPROVAL_MODE_PRODUCTION_DUAL, $approvedAction->meta['approval_mode']);
        $this->assertSame((int) $other->id, (int) $approvedAction->actor_id);
    }

    public function test_production_enabled_still_enforces_dual_approval_and_sends_whatsapp(): void
    {
        $this->settings(FinanceTestingSetting::ENV_PRODUCTION, true);
        [, $submitter] = $this->partnerUser('Sunita');
        [, $other] = $this->partnerUser('Sushma');

        $expense = $this->submit($submitter);
        Http::assertSentCount(1);

        $this->actingAs($submitter, 'sanctum')->postJson(
            "/api/admin/finance/partner-expenses/{$expense->id}/approve"
        )->assertStatus(422);

        $this->actingAs($other, 'sanctum')->postJson(
            "/api/admin/finance/partner-expenses/{$expense->id}/approve"
        )->assertOk();

        Http::assertSentCount(1);
    }

    public function test_switching_to_testing_does_not_make_production_expenses_self_approvable(): void
    {
        $production = $this->settings(FinanceTestingSetting::ENV_PRODUCTION, false);
        [, $submitter] = $this->partnerUser('Sunita');
        [, $other] = $this->partnerUser('Sushma');

        $expense = $this->submit($submitter);
        $production->update(['environment' => FinanceTestingSetting::ENV_TESTING]);

        $this->actingAs($submitter, 'sanctum')->postJson(
            "/api/admin/finance/partner-expenses/{$expense->id}/approve"
        )->assertStatus(422);

        $this->actingAs($other, 'sanctum')->postJson(
            "/api/admin/finance/partner-expenses/{$expense->id}/approve"
        )->assertOk();

        $expense->refresh();
        $this->assertFalse((bool) $expense->is_test);
        $approvedAction = PartnerExpenseAction::query()
            ->where('entity_id', $expense->id)
            ->where('action', 'APPROVED')
            ->firstOrFail();
        $this->assertSame(PartnerExpense::APPROVAL_MODE_PRODUCTION_DUAL, $approvedAction->meta['approval_mode']);
        $this->assertSame(2, FinanceTransaction::query()
            ->where('reference_type', PartnerExpense::class)
            ->where('reference_id', $expense->id)
            ->count());
    }

    public function test_second_partner_can_still_approve_a_test_expense_in_testing_mode(): void
    {
        $this->settings(FinanceTestingSetting::ENV_TESTING, false);
        [, $submitter] = $this->partnerUser('Sunita');
        [, $other] = $this->partnerUser('Sushma');

        $expense = $this->submit($submitter);
        $this->actingAs($other, 'sanctum')->postJson(
            "/api/admin/finance/partner-expenses/{$expense->id}/approve"
        )->assertOk();

        $expense->refresh();
        $this->assertTrue((bool) $expense->is_test);
        $approvedAction = PartnerExpenseAction::query()
            ->where('entity_id', $expense->id)
            ->where('action', 'APPROVED')
            ->firstOrFail();
        $this->assertSame((int) $other->id, (int) $approvedAction->actor_id);
        $this->assertSame(PartnerExpense::APPROVAL_MODE_TESTING_SELF, $approvedAction->meta['approval_mode']);
    }

    public function test_test_postings_are_recorded_but_excluded_from_financial_reports(): void
    {
        $this->settings(FinanceTestingSetting::ENV_TESTING, false);
        [, $actor] = $this->partnerUser('Sunita');
        $this->partnerUser('Sushma');

        $expense = $this->submit($actor);
        $this->actingAs($actor, 'sanctum')->postJson(
            "/api/admin/finance/partner-expenses/{$expense->id}/approve"
        )->assertOk();

        $visible = FinanceTransaction::query()
            ->where('reference_type', PartnerExpense::class)
            ->where('reference_id', $expense->id)
            ->count();
        $all = FinanceTransaction::withoutGlobalScope(ExcludeTestFinanceTransactions::class)
            ->where('reference_type', PartnerExpense::class)
            ->where('reference_id', $expense->id)
            ->count();

        $this->assertSame(0, $visible, 'Test journal rows must never reach production balances/reports.');
        $this->assertSame(2, $all, 'The real balanced posting must still be exercised in testing mode.');

        $this->actingAs($actor, 'sanctum')->getJson('/api/admin/finance/transactions')
            ->assertOk()
            ->assertJsonMissing(['id' => FinanceTransaction::withoutGlobalScope(ExcludeTestFinanceTransactions::class)
                ->where('reference_id', $expense->id)
                ->value('id')]);

        $ledger = $this->actingAs($actor, 'sanctum')->getJson('/api/admin/finance/transactions?type=EXPENSE')
            ->assertOk();
        $this->assertCount(0, $ledger->json('data'));
    }

    public function test_only_super_admin_can_change_settings_and_changes_are_audited(): void
    {
        [, $admin] = $this->partnerUser('Sunita');
        $super = $this->superAdmin();

        $this->actingAs($admin, 'sanctum')->patchJson('/api/admin/finance/testing-settings', [
            'environment' => FinanceTestingSetting::ENV_TESTING,
            'whatsapp_enabled' => false,
        ])->assertForbidden();

        $this->actingAs($super, 'sanctum')->patchJson('/api/admin/finance/testing-settings', [
            'environment' => FinanceTestingSetting::ENV_TESTING,
            'whatsapp_enabled' => false,
        ])->assertOk()
            ->assertJsonPath('data.environment', FinanceTestingSetting::ENV_TESTING)
            ->assertJsonPath('data.whatsappEnabled', false);

        $log = FinanceAuditLog::query()
            ->where('action', 'FINANCE_TESTING_SETTINGS_UPDATED')
            ->firstOrFail();
        $this->assertSame((int) $super->id, (int) $log->actor_id);
        $this->assertSame(FinanceTestingSetting::ENV_PRODUCTION, $log->before['environment']);
        $this->assertSame(FinanceTestingSetting::ENV_TESTING, $log->after['environment']);
        $this->assertTrue($log->before['whatsapp_enabled']);
        $this->assertNotNull($log->created_at);
    }

    public function test_accounting_backfill_endpoint_has_been_removed(): void
    {
        $this->actingAs($this->superAdmin(), 'sanctum')
            ->postJson('/api/admin/finance/partner-expenses/backfill-postings', [])
            ->assertStatus(405);
    }
}
