<?php

namespace Tests\Feature;

use App\Models\FinanceAccount;
use App\Models\FinanceAuditLog;
use App\Models\FinanceTransaction;
use App\Models\Order;
use App\Models\Partner;
use App\Models\PartnerLoan;
use App\Models\ProfitShareRule;
use App\Models\User;
use Database\Seeders\FinanceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class FinancePartnerFoundationTest extends TestCase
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

    private function partner(string $name = 'Test Partner'): Partner
    {
        return Partner::create([
            'name' => $name,
            'status' => Partner::STATUS_ACTIVE,
        ]);
    }

    private function account(string $name = 'Main Bank', string $opening = '0.00'): FinanceAccount
    {
        return FinanceAccount::create([
            'name' => $name,
            'type' => FinanceAccount::TYPE_BANK,
            'opening_balance' => $opening,
            'currency' => 'INR',
            'is_active' => true,
        ]);
    }

    private function paidOrder(string $total): Order
    {
        $customer = User::factory()->create(['role' => User::ROLE_USER]);

        return Order::create([
            'order_number' => 'SF261118100000ABCD',
            'user_id' => $customer->id,
            'status' => Order::STATUS_DELIVERED,
            'payment_status' => Order::PAYMENT_PAID,
            'total_amount' => $total,
            'currency' => 'INR',
            'customer_name' => 'Finance Customer',
            'customer_phone' => '9999999999',
            'delivery_address' => 'Test address',
        ]);
    }

    public function test_partner_master_is_super_admin_only_and_audited(): void
    {
        $superAdmin = $this->superAdmin();
        $admin = $this->admin();
        $customer = $this->customer();

        $this->actingAs($superAdmin, 'sanctum')
            ->postJson('/api/admin/finance/partners', [
                'name' => 'Partner One',
                'phone' => '9876543210',
                'joined_on' => '2026-01-01',
            ])
            ->assertCreated()
            ->assertJsonPath('data.name', 'Partner One')
            ->assertJsonPath('data.status', 'ACTIVE');

        $this->assertDatabaseHas('partners', ['name' => 'Partner One']);
        $this->assertDatabaseHas('finance_audit_logs', [
            'action' => 'PARTNER_CREATED',
            'entity_type' => 'partner',
            'actor_id' => $superAdmin->id,
        ]);

        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/admin/finance/partners', ['name' => 'Not allowed'])
            ->assertForbidden();

        $this->actingAs($customer, 'sanctum')
            ->getJson('/api/admin/finance/partners')
            ->assertForbidden();

        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/admin/finance/partners')
            ->assertOk()
            ->assertJsonPath('data.0.name', 'Partner One');
    }

    public function test_transaction_idempotency_and_reversal_are_role_governed(): void
    {
        $admin = $this->admin();
        $superAdmin = $this->superAdmin();
        $partner = $this->partner();
        $account = $this->account('Cash Desk', '1000.00');

        $payload = [
            'account_id' => $account->id,
            'partner_id' => $partner->id,
            'category' => FinanceTransaction::CATEGORY_OPERATING_EXPENSE,
            'amount' => '125.50',
            'transaction_date' => '2026-11-18',
            'description' => 'Office supplies',
            'idempotency_key' => 'expense-125',
        ];

        $first = $this->actingAs($admin, 'sanctum')
            ->postJson('/api/admin/finance/transactions', $payload)
            ->assertCreated()
            ->assertJsonPath('replayed', false)
            ->assertJsonPath('data.direction', FinanceTransaction::DIRECTION_CREDIT)
            ->assertJsonPath('data.amount', '125.50');

        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/admin/finance/transactions', $payload)
            ->assertOk()
            ->assertJsonPath('replayed', true)
            ->assertJsonPath('data.id', $first->json('data.id'));

        $this->assertSame(1, FinanceTransaction::query()->count());

        $transactionId = $first->json('data.id');

        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/admin/finance/transactions/{$transactionId}/reverse", [
                'reason' => 'Entered against the wrong account',
            ])
            ->assertForbidden();

        $reversal = $this->actingAs($superAdmin, 'sanctum')
            ->postJson("/api/admin/finance/transactions/{$transactionId}/reverse", [
                'reason' => 'Entered against the wrong account',
            ])
            ->assertCreated()
            ->assertJsonPath('data.category', FinanceTransaction::CATEGORY_REVERSAL)
            ->assertJsonPath('data.direction', FinanceTransaction::DIRECTION_DEBIT)
            ->assertJsonPath('data.reversal_of_id', $transactionId);

        $this->actingAs($superAdmin, 'sanctum')
            ->postJson("/api/admin/finance/transactions/{$transactionId}/reverse", [
                'reason' => 'Entered against the wrong account',
            ])
            ->assertCreated()
            ->assertJsonPath('data.id', $reversal->json('data.id'));

        $this->assertSame(2, FinanceTransaction::query()->count());
        $this->assertDatabaseHas('finance_audit_logs', [
            'action' => 'TRANSACTION_REVERSED',
            'entity_type' => 'finance_transaction',
            'entity_id' => $transactionId,
            'actor_id' => $superAdmin->id,
        ]);

        // The compensating row nets the original out without deleting history.
        $account->refresh();
        $this->assertSame(
            100000,
            app(\App\Services\Finance\FinanceLedgerService::class)->accountBalanceMinor($account)
        );
    }

    public function test_capital_drawings_and_loan_principal_are_excluded_from_operating_expenses(): void
    {
        $admin = $this->admin();
        $partner = $this->partner();
        $account = $this->account();

        $this->paidOrder('300.00');

        foreach ([
            [FinanceTransaction::CATEGORY_CAPITAL_CONTRIBUTION, '1000.00'],
            [FinanceTransaction::CATEGORY_PARTNER_WITHDRAWAL, '200.00'],
            [FinanceTransaction::CATEGORY_OPERATING_EXPENSE, '50.00'],
        ] as [$category, $amount]) {
            $this->actingAs($admin, 'sanctum')
                ->postJson('/api/admin/finance/transactions', [
                    'account_id' => $account->id,
                    'partner_id' => $partner->id,
                    'category' => $category,
                    'amount' => $amount,
                    'transaction_date' => '2026-11-18',
                    'description' => $category,
                ])
                ->assertCreated();
        }

        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/admin/finance/loans', [
                'partner_id' => $partner->id,
                'account_id' => $account->id,
                'direction' => PartnerLoan::DIRECTION_IN,
                'principal' => '5000.00',
                'started_on' => '2026-11-18',
            ])
            ->assertCreated();

        $response = $this->actingAs($admin, 'sanctum')
            ->getJson('/api/admin/finance/overview')
            ->assertOk();

        $response->assertJsonPath('data.summary.recognizedRevenue', '300.00')
            ->assertJsonPath('data.summary.recordedOperatingExpenses', '50.00')
            ->assertJsonPath('data.summary.operatingProfit', '250.00')
            ->assertJsonPath('data.summary.capitalContributions', '1000.00')
            ->assertJsonPath('data.summary.partnerWithdrawals', '200.00')
            ->assertJsonPath('data.summary.loanPrincipalReceived', '5000.00');

        $this->assertDatabaseMissing('finance_transactions', [
            'category' => FinanceTransaction::CATEGORY_OPERATING_EXPENSE,
            'amount' => '5000.00',
        ]);
    }

    public function test_withdrawal_returns_reduce_drawings_and_are_not_operating_expenses(): void
    {
        $admin = $this->admin();
        $partner = $this->partner();
        $account = $this->account();

        $this->paidOrder('300.00');

        foreach ([
            [FinanceTransaction::CATEGORY_PARTNER_WITHDRAWAL, '200.00'],
            [FinanceTransaction::CATEGORY_PARTNER_WITHDRAWAL_RETURN, '50.00'],
            [FinanceTransaction::CATEGORY_OPERATING_EXPENSE, '20.00'],
        ] as [$category, $amount]) {
            $this->actingAs($admin, 'sanctum')
                ->postJson('/api/admin/finance/transactions', [
                    'account_id' => $account->id,
                    'partner_id' => $partner->id,
                    'category' => $category,
                    'amount' => $amount,
                    'transaction_date' => '2026-11-18',
                    'description' => $category,
                ])
                ->assertCreated();
        }

        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/admin/finance/overview')
            ->assertOk()
            ->assertJsonPath('data.summary.recordedOperatingExpenses', '20.00')
            ->assertJsonPath('data.summary.operatingProfit', '280.00')
            ->assertJsonPath('data.summary.partnerWithdrawals', '150.00')
            ->assertJsonPath('data.summary.withdrawalReturns', '50.00');

        $pnl = $this->actingAs($admin, 'sanctum')
            ->getJson('/api/admin/finance/reports/pnl?from=2026-11-01&to=2026-11-30')
            ->assertOk();

        $returnLine = collect($pnl->json('lines'))->firstWhere('lineItem', 'Partner withdrawal returns');
        $this->assertSame('50.00', $returnLine['amount']);
        $this->assertSame('20.00', $pnl->json('summary.operatingExpenses'));

        $cashFlow = $this->actingAs($admin, 'sanctum')
            ->getJson('/api/admin/finance/reports/cash-flow?from=2026-11-01&to=2026-11-30')
            ->assertOk();

        $this->assertSame('50.00', collect($cashFlow->json('lines'))
            ->firstWhere('lineItem', 'Partner withdrawal returns received')['amount']);
        $this->assertSame('-200.00', collect($cashFlow->json('lines'))
            ->firstWhere('lineItem', 'Partner drawings paid')['amount']);
    }

    public function test_loan_repayment_uses_loan_direction_and_closes_the_loan(): void
    {
        $admin = $this->admin();
        $partner = $this->partner();
        $account = $this->account();

        $loanResponse = $this->actingAs($admin, 'sanctum')
            ->postJson('/api/admin/finance/loans', [
                'partner_id' => $partner->id,
                'account_id' => $account->id,
                'direction' => PartnerLoan::DIRECTION_IN,
                'principal' => '1000.00',
                'started_on' => '2026-11-18',
            ])
            ->assertCreated();

        $loanId = $loanResponse->json('data.id');
        $this->assertSame('1000.00', $loanResponse->json('data.outstandingPrincipal'));

        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/admin/finance/transactions', [
                'account_id' => $account->id,
                'partner_id' => $partner->id,
                'category' => FinanceTransaction::CATEGORY_PARTNER_LOAN_REPAYMENT,
                'loan_id' => $loanId,
                'amount' => '1000.00',
                'transaction_date' => '2026-11-18',
                'description' => 'Loan repayment',
            ])
            ->assertCreated()
            ->assertJsonPath('data.direction', FinanceTransaction::DIRECTION_CREDIT);

        $this->assertDatabaseHas('partner_loans', [
            'id' => $loanId,
            'status' => PartnerLoan::STATUS_CLOSED,
        ]);

        $this->actingAs($admin, 'sanctum')
            ->getJson("/api/admin/finance/loans/{$loanId}")
            ->assertOk()
            ->assertJsonPath('data.outstandingPrincipal', '0.00');
    }

    public function test_share_rules_are_super_admin_only_and_must_total_one_hundred(): void
    {
        $admin = $this->admin();
        $superAdmin = $this->superAdmin();
        $first = $this->partner('Partner A');
        $second = $this->partner('Partner B');

        $payload = [
            'partners' => [
                ['partner_id' => $first->id, 'share_percentage' => '40.00'],
                ['partner_id' => $second->id, 'share_percentage' => '40.00'],
            ],
            'effective_from' => '2026-11-18',
        ];

        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/admin/finance/share-rules', $payload)
            ->assertForbidden();

        $this->actingAs($superAdmin, 'sanctum')
            ->postJson('/api/admin/finance/share-rules', $payload)
            ->assertUnprocessable();

        $payload['partners'][0]['share_percentage'] = '50.00';
        $payload['partners'][1]['share_percentage'] = '50.00';

        $this->actingAs($superAdmin, 'sanctum')
            ->postJson('/api/admin/finance/share-rules', $payload)
            ->assertCreated()
            ->assertJsonCount(2, 'data');

        $this->assertSame(2, ProfitShareRule::query()->count());
        $this->assertDatabaseHas('finance_audit_logs', [
            'action' => 'SHARE_RULE_CREATED',
            'entity_type' => 'profit_share_rule',
            'actor_id' => $superAdmin->id,
        ]);

        $payload['partners'][0]['share_percentage'] = '60.00';
        $payload['partners'][1]['partner_id'] = $first->id;

        $this->actingAs($superAdmin, 'sanctum')
            ->postJson('/api/admin/finance/share-rules', $payload)
            ->assertUnprocessable();
    }

    public function test_initial_share_seeder_is_idempotent_and_reads_partners_from_database(): void
    {
        $this->partner('Partner A');
        $this->partner('Partner B');

        config()->set('finance.initial_share_percentages', ['50', '50']);
        config()->set('finance.initial_share_effective_from', '2026-11-18');

        $this->seed(FinanceSeeder::class);
        $this->seed(FinanceSeeder::class);

        $this->assertSame(2, ProfitShareRule::query()->count());
        $this->assertSame(
            ['50.00', '50.00'],
            ProfitShareRule::query()->orderBy('id')->pluck('share_percentage')->all()
        );
        $this->assertSame(
            1,
            ProfitShareRule::query()->distinct()->count('rule_key')
        );
        $this->assertSame(2, FinanceAuditLog::query()->where('action', 'SHARE_RULE_CREATED')->count());
    }

    public function test_customer_cannot_access_any_finance_endpoint(): void
    {
        $customer = $this->customer();

        foreach ([
            '/api/admin/finance/overview',
            '/api/admin/finance/partners',
            '/api/admin/finance/accounts',
            '/api/admin/finance/transactions',
            '/api/admin/finance/loans',
            '/api/admin/finance/share-rules',
        ] as $uri) {
            $this->actingAs($customer, 'sanctum')
                ->getJson($uri)
                ->assertForbidden();
        }
    }
}
