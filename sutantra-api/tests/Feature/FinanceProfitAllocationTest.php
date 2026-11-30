<?php

namespace Tests\Feature;

use App\Models\FinanceAccount;
use App\Models\FinanceAuditLog;
use App\Models\FinanceTransaction;
use App\Models\Order;
use App\Models\Partner;
use App\Models\ProfitAllocation;
use App\Models\ProfitShareRule;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class FinanceProfitAllocationTest extends TestCase
{
    use RefreshDatabase;

    private function superAdmin(): User
    {
        return User::factory()->create(['role' => User::ROLE_SUPER_ADMIN]);
    }

    private function admin(): User
    {
        return User::factory()->create(['role' => User::ROLE_ADMIN]);
    }

    private function customer(): User
    {
        return User::factory()->create(['role' => User::ROLE_USER]);
    }

    private function partner(string $name): Partner
    {
        return Partner::create(['name' => $name, 'status' => Partner::STATUS_ACTIVE]);
    }

    private function account(): FinanceAccount
    {
        return FinanceAccount::create([
            'name' => 'Main Bank',
            'type' => FinanceAccount::TYPE_BANK,
            'opening_balance' => '0.00',
            'currency' => 'INR',
            'is_active' => true,
        ]);
    }

    /**
     * @param  array<int, array{partner: Partner, percentage: string}>  $shares
     */
    private function shareRules(array $shares, string $from, ?string $to = null, string $key = 'TEST-RULE'): void
    {
        foreach ($shares as $share) {
            ProfitShareRule::create([
                'rule_key' => $key,
                'partner_id' => $share['partner']->id,
                'share_percentage' => $share['percentage'],
                'effective_from' => $from,
                'effective_to' => $to,
                'is_active' => true,
            ]);
        }
    }

    private function paidOrder(string $total, string $createdAt): Order
    {
        $user = User::factory()->create(['role' => User::ROLE_USER]);
        $order = Order::create([
            'order_number' => 'SF'.strtoupper(bin2hex(random_bytes(8))),
            'user_id' => $user->id,
            'status' => Order::STATUS_DELIVERED,
            'payment_status' => Order::PAYMENT_PAID,
            'total_amount' => $total,
            'currency' => 'INR',
            'customer_name' => 'Finance Customer',
            'customer_phone' => '9999999999',
            'delivery_address' => 'Test address',
        ]);
        $order->created_at = $createdAt;
        $order->save();

        return $order;
    }

    private function postExpense(User $actor, FinanceAccount $account, string $amount, string $date): void
    {
        $this->actingAs($actor, 'sanctum')
            ->postJson('/api/admin/finance/transactions', [
                'account_id' => $account->id,
                'category' => FinanceTransaction::CATEGORY_OPERATING_EXPENSE,
                'amount' => $amount,
                'transaction_date' => $date,
                'description' => 'Period operating expense',
            ])
            ->assertCreated();
    }

    private function createAllocation(User $actor, string $from, string $to, array $extra = [])
    {
        return $this->actingAs($actor, 'sanctum')
            ->postJson('/api/admin/finance/allocations', array_merge([
                'period_start' => $from,
                'period_end' => $to,
            ], $extra));
    }

    public function test_allocation_freezes_period_figures_and_splits_profit_by_effective_rules(): void
    {
        $superAdmin = $this->superAdmin();
        $first = $this->partner('Partner A');
        $second = $this->partner('Partner B');
        $account = $this->account();

        $this->shareRules([
            ['partner' => $first, 'percentage' => '50.00'],
            ['partner' => $second, 'percentage' => '50.00'],
        ], '2026-01-01');

        $this->paidOrder('1000.00', '2026-11-05 10:00:00');
        $this->paidOrder('500.00', '2026-12-05 10:00:00');
        $this->postExpense($superAdmin, $account, '200.00', '2026-11-10');

        $response = $this->createAllocation($superAdmin, '2026-11-01', '2026-11-30')
            ->assertCreated()
            ->assertJsonPath('data.status', ProfitAllocation::STATUS_DRAFT)
            ->assertJsonPath('data.recognizedRevenue', '1000.00')
            ->assertJsonPath('data.recordedOperatingExpenses', '200.00')
            ->assertJsonPath('data.operatingProfit', '800.00')
            ->assertJsonPath('data.ruleKey', 'TEST-RULE')
            ->assertJsonCount(2, 'data.partners');

        $allocationId = $response->json('data.id');

        $this->assertSame(
            ['400.00', '400.00'],
            collect($response->json('data.partners'))->pluck('allocatedAmount')->all()
        );
        $this->assertDatabaseHas('profit_allocations', [
            'id' => $allocationId,
            'period_start' => '2026-11-01',
            'period_end' => '2026-11-30',
            'operating_profit' => '800.00',
        ]);
        $this->assertDatabaseHas('finance_audit_logs', [
            'action' => 'ALLOCATION_CREATED',
            'entity_type' => 'profit_allocation',
            'entity_id' => $allocationId,
            'actor_id' => $superAdmin->id,
        ]);
    }

    public function test_allocations_are_role_governed_and_periods_cannot_overlap(): void
    {
        $superAdmin = $this->superAdmin();
        $admin = $this->admin();
        $customer = $this->customer();
        $first = $this->partner('Partner A');
        $second = $this->partner('Partner B');

        $this->shareRules([
            ['partner' => $first, 'percentage' => '50.00'],
            ['partner' => $second, 'percentage' => '50.00'],
        ], '2026-01-01');
        $this->paidOrder('1000.00', '2026-11-05 10:00:00');

        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/admin/finance/allocations', [
                'period_start' => '2026-11-01',
                'period_end' => '2026-11-30',
            ])
            ->assertForbidden();

        $this->actingAs($customer, 'sanctum')
            ->getJson('/api/admin/finance/allocations')
            ->assertForbidden();

        $this->createAllocation($superAdmin, '2026-11-01', '2026-11-30')->assertCreated();

        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/admin/finance/allocations')
            ->assertOk()
            ->assertJsonCount(1, 'data');

        $this->createAllocation($superAdmin, '2026-11-15', '2026-12-15')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('period');
    }

    public function test_finalize_posts_distributions_and_reversal_compensates_them(): void
    {
        $superAdmin = $this->superAdmin();
        $first = $this->partner('Partner A');
        $second = $this->partner('Partner B');
        $account = $this->account();

        $this->shareRules([
            ['partner' => $first, 'percentage' => '50.00'],
            ['partner' => $second, 'percentage' => '50.00'],
        ], '2026-01-01');
        $this->paidOrder('1000.00', '2026-11-05 10:00:00');
        $this->postExpense($superAdmin, $account, '200.00', '2026-11-10');

        $allocation = $this->createAllocation($superAdmin, '2026-11-01', '2026-11-30')->assertCreated();
        $allocationId = $allocation->json('data.id');

        $this->actingAs($superAdmin, 'sanctum')
            ->postJson("/api/admin/finance/allocations/{$allocationId}/finalize", [
                'account_id' => $account->id,
            ])
            ->assertOk()
            ->assertJsonPath('data.status', ProfitAllocation::STATUS_FINALIZED);

        $distributions = FinanceTransaction::query()
            ->where('category', FinanceTransaction::CATEGORY_PROFIT_DISTRIBUTION)
            ->get();

        $this->assertCount(2, $distributions);
        $this->assertSame(
            ['400.00', '400.00'],
            $distributions->sortBy('id')->pluck('amount')->map(fn ($amount) => (string) $amount)->all()
        );
        $this->assertTrue($distributions->every(fn ($row) => $row->direction === FinanceTransaction::DIRECTION_CREDIT));
        $this->assertTrue($distributions->every(fn ($row) => $row->reference_type === ProfitAllocation::class));

        // The ledger shows the non-cash allocation separately from the cash
        // distribution, so a profit credit is never mistaken for a payment.
        $profitRows = $this->actingAs($superAdmin, 'sanctum')
            ->getJson('/api/admin/finance/transactions?type=PROFIT')
            ->assertOk();
        $this->assertSame(2, $profitRows->json('meta.total'));
        $this->assertSame(
            ['400.00', '400.00'],
            collect($profitRows->json('data'))->pluck('amount')->sort()->values()->all()
        );
        $this->assertTrue(collect($profitRows->json('data'))->every(fn ($row) => $row['sign'] === 1));

        $paymentRows = $this->actingAs($superAdmin, 'sanctum')
            ->getJson('/api/admin/finance/transactions?type=PAYMENT')
            ->assertOk();
        $this->assertSame(2, $paymentRows->json('meta.total'));
        $this->assertTrue(collect($paymentRows->json('data'))->every(fn ($row) => $row['sign'] === -1));

        $this->actingAs($superAdmin, 'sanctum')
            ->getJson('/api/admin/finance/overview')
            ->assertOk()
            ->assertJsonPath('data.summary.profitDistributions', '800.00')
            ->assertJsonPath('data.summary.recordedOperatingExpenses', '200.00')
            ->assertJsonPath('data.summary.operatingProfit', '800.00');

        $this->actingAs($superAdmin, 'sanctum')
            ->postJson("/api/admin/finance/allocations/{$allocationId}/finalize", [
                'account_id' => $account->id,
            ])
            ->assertUnprocessable();

        $this->actingAs($superAdmin, 'sanctum')
            ->postJson("/api/admin/finance/allocations/{$allocationId}/reverse", [
                'reason' => 'Revenue later refunded',
            ])
            ->assertOk()
            ->assertJsonPath('data.status', ProfitAllocation::STATUS_REVERSED)
            ->assertJsonPath('data.reversalReason', 'Revenue later refunded');

        $this->assertSame(2, FinanceTransaction::query()
            ->where('category', FinanceTransaction::CATEGORY_REVERSAL)
            ->count());

        $reversedProfitRows = $this->actingAs($superAdmin, 'sanctum')
            ->getJson('/api/admin/finance/transactions?type=PROFIT')
            ->assertOk();
        $this->assertSame(0, $reversedProfitRows->json('meta.total'));

        $refundRows = $this->actingAs($superAdmin, 'sanctum')
            ->getJson('/api/admin/finance/transactions?type=REFUND')
            ->assertOk();
        $this->assertSame(2, $refundRows->json('meta.total'));
        $this->assertTrue(collect($refundRows->json('data'))->every(fn ($row) => $row['sign'] === 1));

        $this->actingAs($superAdmin, 'sanctum')
            ->getJson('/api/admin/finance/overview')
            ->assertOk()
            ->assertJsonPath('data.summary.profitDistributions', '0.00')
            ->assertJsonPath('data.summary.operatingProfit', '800.00');

        $this->assertDatabaseHas('finance_audit_logs', [
            'action' => 'ALLOCATION_REVERSED',
            'entity_type' => 'profit_allocation',
            'entity_id' => $allocationId,
        ]);
    }

    public function test_share_rule_must_cover_the_entire_period(): void
    {
        $superAdmin = $this->superAdmin();
        $first = $this->partner('Partner A');
        $second = $this->partner('Partner B');

        $this->shareRules([
            ['partner' => $first, 'percentage' => '50.00'],
            ['partner' => $second, 'percentage' => '50.00'],
        ], '2026-11-10', '2026-11-20');
        $this->paidOrder('1000.00', '2026-11-15 10:00:00');

        $this->createAllocation($superAdmin, '2026-11-01', '2026-11-30')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('period');
    }

    public function test_draft_can_be_deleted_and_the_period_reused(): void
    {
        $superAdmin = $this->superAdmin();
        $first = $this->partner('Partner A');
        $second = $this->partner('Partner B');

        $this->shareRules([
            ['partner' => $first, 'percentage' => '50.00'],
            ['partner' => $second, 'percentage' => '50.00'],
        ], '2026-01-01');
        $this->paidOrder('1000.00', '2026-11-05 10:00:00');

        $firstResponse = $this->createAllocation($superAdmin, '2026-11-01', '2026-11-30')->assertCreated();
        $allocationId = $firstResponse->json('data.id');

        $this->actingAs($superAdmin, 'sanctum')
            ->deleteJson("/api/admin/finance/allocations/{$allocationId}")
            ->assertOk();

        $this->assertDatabaseMissing('profit_allocations', ['id' => $allocationId]);
        $this->assertDatabaseHas('finance_audit_logs', [
            'action' => 'ALLOCATION_DELETED',
            'entity_id' => $allocationId,
        ]);

        $this->createAllocation($superAdmin, '2026-11-01', '2026-11-30')->assertCreated();
    }

    public function test_non_positive_profit_and_invalid_period_are_rejected(): void
    {
        $superAdmin = $this->superAdmin();
        $first = $this->partner('Partner A');
        $second = $this->partner('Partner B');
        $account = $this->account();

        $this->shareRules([
            ['partner' => $first, 'percentage' => '50.00'],
            ['partner' => $second, 'percentage' => '50.00'],
        ], '2026-01-01');
        $this->paidOrder('1000.00', '2026-11-05 10:00:00');
        $this->postExpense($superAdmin, $account, '1200.00', '2026-11-10');

        $this->createAllocation($superAdmin, '2026-11-01', '2026-11-30')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('period');

        $this->createAllocation($superAdmin, '2026-11-30', '2026-11-01')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('period_end');
    }

    public function test_rounding_remainder_is_assigned_deterministically(): void
    {
        $superAdmin = $this->superAdmin();
        $first = $this->partner('Partner A');
        $second = $this->partner('Partner B');

        $this->shareRules([
            ['partner' => $first, 'percentage' => '50.00'],
            ['partner' => $second, 'percentage' => '50.00'],
        ], '2026-01-01');
        $this->paidOrder('0.01', '2026-11-05 10:00:00');

        $response = $this->createAllocation($superAdmin, '2026-11-01', '2026-11-30')
            ->assertCreated()
            ->assertJsonPath('data.operatingProfit', '0.01');

        $this->assertSame(
            ['0.01', '0.00'],
            collect($response->json('data.partners'))->pluck('allocatedAmount')->all()
        );
    }
}
