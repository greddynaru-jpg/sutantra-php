<?php

namespace Tests\Feature;

use App\Models\FinanceAccount;
use App\Models\FinanceTransaction;
use App\Models\Order;
use App\Models\Partner;
use App\Models\PartnerLoan;
use App\Models\ProfitShareRule;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class FinanceReportTest extends TestCase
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

    private function partner(string $name): Partner
    {
        return Partner::create(['name' => $name, 'status' => Partner::STATUS_ACTIVE]);
    }

    private function account(string $opening = '0.00'): FinanceAccount
    {
        $account = FinanceAccount::create([
            'name' => 'Main Bank',
            'type' => FinanceAccount::TYPE_BANK,
            'opening_balance' => $opening,
            'currency' => 'INR',
            'is_active' => true,
        ]);
        $account->created_at = '2026-01-01 00:00:00';
        $account->save();

        return $account;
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
            'customer_name' => 'Report Customer',
            'customer_phone' => '9999999999',
            'delivery_address' => 'Test address',
        ]);
        $order->created_at = $createdAt;
        $order->save();

        return $order;
    }

    private function postTransaction(User $actor, FinanceAccount $account, string $category, string $amount, string $date, array $extra = []): void
    {
        $this->actingAs($actor, 'sanctum')
            ->postJson('/api/admin/finance/transactions', array_merge([
                'account_id' => $account->id,
                'category' => $category,
                'amount' => $amount,
                'transaction_date' => $date,
                'description' => $category,
            ], $extra))
            ->assertCreated();
    }

    public function test_profit_and_loss_reports_period_figures_with_operating_profit_separate(): void
    {
        $superAdmin = $this->superAdmin();
        $partner = $this->partner('Partner A');
        $account = $this->account();

        $this->paidOrder('1000.00', '2026-11-05 10:00:00');
        $this->paidOrder('500.00', '2026-12-05 10:00:00');
        $this->postTransaction($superAdmin, $account, FinanceTransaction::CATEGORY_OPERATING_EXPENSE, '200.00', '2026-11-10');
        $this->postTransaction($superAdmin, $account, FinanceTransaction::CATEGORY_CAPITAL_CONTRIBUTION, '500.00', '2026-11-11', ['partner_id' => $partner->id]);
        $this->postTransaction($superAdmin, $account, FinanceTransaction::CATEGORY_PARTNER_WITHDRAWAL, '100.00', '2026-11-12', ['partner_id' => $partner->id]);
        $this->postTransaction($superAdmin, $account, FinanceTransaction::CATEGORY_PROFIT_DISTRIBUTION, '300.00', '2026-11-13', ['partner_id' => $partner->id]);

        $response = $this->actingAs($superAdmin, 'sanctum')
            ->getJson('/api/admin/finance/reports/pnl?from=2026-11-01&to=2026-11-30')
            ->assertOk()
            ->assertJsonPath('summary.recognizedRevenue', '1000.00')
            ->assertJsonPath('summary.operatingExpenses', '200.00')
            ->assertJsonPath('summary.operatingProfit', '800.00')
            ->assertJsonFragment(['lineItem' => 'Capital contributions', 'amount' => '500.00'])
            ->assertJsonFragment(['lineItem' => 'Partner drawings', 'amount' => '100.00'])
            ->assertJsonFragment(['lineItem' => 'Profit distributions', 'amount' => '300.00']);

        $line = fn (string $label): ?array => collect($response->json('lines'))
            ->firstWhere('lineItem', $label);

        $this->assertSame('0.00', $line('Loan principal received')['amount'] ?? null);
        $this->assertSame('0.00', $line('Loan principal given')['amount'] ?? null);
    }

    public function test_pnl_csv_download_is_excel_compatible(): void
    {
        $superAdmin = $this->superAdmin();
        $account = $this->account();
        $this->paidOrder('1000.00', '2026-11-05 10:00:00');
        $this->postTransaction($superAdmin, $account, FinanceTransaction::CATEGORY_OPERATING_EXPENSE, '200.00', '2026-11-10');

        $response = $this->actingAs($superAdmin, 'sanctum')
            ->get('/api/admin/finance/reports/pnl?from=2026-11-01&to=2026-11-30&format=csv')
            ->assertOk()
            ->assertHeader('Content-Type', 'text/csv; charset=UTF-8');

        $response->assertHeader('Content-Disposition');
        $content = $response->streamedContent();

        $this->assertStringStartsWith("\xEF\xBB\xBF", $content);
        $this->assertStringContainsString("Section,Line Item,Amount (₹)\r\n", $content);
        $this->assertStringContainsString("Operating profit,800.00", $content);
        $this->assertStringContainsString('SUTANTRA-PROFIT-AND-LOSS-2026-11-01-to-2026-11-30.csv',
            $response->headers->get('Content-Disposition'));
    }

    public function test_balance_sheet_separates_cash_loans_and_equity(): void
    {
        $superAdmin = $this->superAdmin();
        $partner = $this->partner('Partner A');
        $account = $this->account();

        $this->paidOrder('800.00', '2026-11-05 10:00:00');
        $this->postTransaction($superAdmin, $account, FinanceTransaction::CATEGORY_CAPITAL_CONTRIBUTION, '1000.00', '2026-11-06', ['partner_id' => $partner->id]);
        $this->postTransaction($superAdmin, $account, FinanceTransaction::CATEGORY_OPERATING_EXPENSE, '200.00', '2026-11-07');
        $this->postTransaction($superAdmin, $account, FinanceTransaction::CATEGORY_PARTNER_WITHDRAWAL, '100.00', '2026-11-08', ['partner_id' => $partner->id]);
        $this->postTransaction($superAdmin, $account, FinanceTransaction::CATEGORY_PROFIT_DISTRIBUTION, '200.00', '2026-11-09', ['partner_id' => $partner->id]);

        $this->actingAs($superAdmin, 'sanctum')
            ->postJson('/api/admin/finance/loans', [
                'partner_id' => $partner->id,
                'account_id' => $account->id,
                'direction' => PartnerLoan::DIRECTION_IN,
                'principal' => '500.00',
                'started_on' => '2026-11-10',
            ])->assertCreated();

        $this->actingAs($superAdmin, 'sanctum')
            ->postJson('/api/admin/finance/loans', [
                'partner_id' => $partner->id,
                'account_id' => $account->id,
                'direction' => PartnerLoan::DIRECTION_OUT,
                'principal' => '300.00',
                'started_on' => '2026-11-11',
            ])->assertCreated();

        $response = $this->actingAs($superAdmin, 'sanctum')
            ->getJson('/api/admin/finance/reports/balance-sheet?as_of=2026-11-30')
            ->assertOk();

        $response->assertJsonPath('summary.cashAndBank', '700.00')
            ->assertJsonPath('summary.loanReceivables', '300.00')
            ->assertJsonPath('summary.loanPayables', '500.00')
            ->assertJsonPath('summary.equity', '1300.00')
            ->assertJsonPath('summary.balancingDifference', '-800.00')
            ->assertJsonFragment(['lineItem' => 'Retained operating profit', 'amount' => '600.00']);
    }

    public function test_cash_flow_categories_match_the_change_in_cash(): void
    {
        $superAdmin = $this->superAdmin();
        $partner = $this->partner('Partner A');
        $account = $this->account();

        $this->postTransaction($superAdmin, $account, FinanceTransaction::CATEGORY_REVENUE_RECEIPT, '1000.00', '2026-11-02');
        $this->postTransaction($superAdmin, $account, FinanceTransaction::CATEGORY_OPERATING_EXPENSE, '200.00', '2026-11-03');
        $this->postTransaction($superAdmin, $account, FinanceTransaction::CATEGORY_CAPITAL_CONTRIBUTION, '500.00', '2026-11-04', ['partner_id' => $partner->id]);
        $this->postTransaction($superAdmin, $account, FinanceTransaction::CATEGORY_PARTNER_WITHDRAWAL, '100.00', '2026-11-05', ['partner_id' => $partner->id]);

        $response = $this->actingAs($superAdmin, 'sanctum')
            ->getJson('/api/admin/finance/reports/cash-flow?from=2026-11-01&to=2026-11-30')
            ->assertOk();

        $response->assertJsonPath('summary.operatingCashFlow', '800.00')
            ->assertJsonPath('summary.financingCashFlow', '400.00')
            ->assertJsonPath('summary.netCashMovement', '1200.00')
            ->assertJsonPath('summary.openingCash', '0.00')
            ->assertJsonPath('summary.closingCash', '1200.00');
    }

    public function test_ledger_export_quotes_commas_and_neutralises_formula_text(): void
    {
        $superAdmin = $this->superAdmin();
        $account = $this->account();

        $this->actingAs($superAdmin, 'sanctum')
            ->postJson('/api/admin/finance/transactions', [
                'account_id' => $account->id,
                'category' => FinanceTransaction::CATEGORY_OPERATING_EXPENSE,
                'amount' => '10.00',
                'transaction_date' => '2026-11-10',
                'description' => '=SUM(1+1), dangerous',
            ])->assertCreated();

        $response = $this->actingAs($superAdmin, 'sanctum')
            ->get('/api/admin/finance/reports/ledger?from=2026-11-01&to=2026-11-30&format=csv')
            ->assertOk();

        $content = $response->streamedContent();

        $this->assertStringContainsString("'=SUM(1+1), dangerous", $content);
        $this->assertStringContainsString("\"'=SUM(1+1), dangerous\"", $content);
        $this->assertStringContainsString('Transaction Number,Date,Account,Partner,Category', $content);
    }

    public function test_partner_statements_aggregate_each_partner_separately(): void
    {
        $superAdmin = $this->superAdmin();
        $account = $this->account();
        $first = $this->partner('Partner A');
        $second = $this->partner('Partner B');

        $this->postTransaction($superAdmin, $account, FinanceTransaction::CATEGORY_CAPITAL_CONTRIBUTION, '1000.00', '2026-11-02', ['partner_id' => $first->id]);
        $this->postTransaction($superAdmin, $account, FinanceTransaction::CATEGORY_CAPITAL_CONTRIBUTION, '600.00', '2026-11-03', ['partner_id' => $second->id]);
        $this->postTransaction($superAdmin, $account, FinanceTransaction::CATEGORY_PARTNER_WITHDRAWAL, '100.00', '2026-11-04', ['partner_id' => $first->id]);
        $this->postTransaction($superAdmin, $account, FinanceTransaction::CATEGORY_PARTNER_WITHDRAWAL, '250.00', '2026-11-05', ['partner_id' => $second->id]);

        $response = $this->actingAs($superAdmin, 'sanctum')
            ->getJson('/api/admin/finance/reports/partners?from=2026-11-01&to=2026-11-30')
            ->assertOk()
            ->assertJsonCount(2, 'data');

        $data = collect($response->json('data'))->keyBy('partnerName');
        $drawings = fn (string $name): ?array => collect($data[$name]['lines'])
            ->firstWhere('category', FinanceTransaction::CATEGORY_PARTNER_WITHDRAWAL);

        $this->assertSame('100.00', $drawings('Partner A')['outflow'] ?? null);
        $this->assertSame('250.00', $drawings('Partner B')['outflow'] ?? null);
    }

    public function test_customers_cannot_read_reports_and_admins_can(): void
    {
        $admin = $this->admin();
        $customer = User::factory()->create(['role' => User::ROLE_USER]);

        foreach ([
            '/api/admin/finance/reports/pnl',
            '/api/admin/finance/reports/balance-sheet',
            '/api/admin/finance/reports/cash-flow',
            '/api/admin/finance/reports/ledger',
            '/api/admin/finance/reports/partners',
        ] as $uri) {
            $this->actingAs($customer, 'sanctum')->getJson($uri)->assertForbidden();
            $this->actingAs($admin, 'sanctum')->getJson($uri)->assertOk();
        }
    }

    public function test_financial_year_and_quarter_filters_use_april_to_march_boundaries(): void
    {
        $superAdmin = $this->superAdmin();

        $this->paidOrder('1000.00', '2026-03-15 10:00:00');
        $this->paidOrder('500.00', '2026-04-15 10:00:00');

        $this->actingAs($superAdmin, 'sanctum')
            ->getJson('/api/admin/finance/reports/pnl?financial_year=2026-27')
            ->assertOk()
            ->assertJsonPath('summary.recognizedRevenue', '500.00')
            ->assertJsonPath('financialYear', '2026-27');

        $this->actingAs($superAdmin, 'sanctum')
            ->getJson('/api/admin/finance/reports/pnl?financial_year=2025-26&quarter=4')
            ->assertOk()
            ->assertJsonPath('summary.recognizedRevenue', '1000.00');

        $this->actingAs($superAdmin, 'sanctum')
            ->getJson('/api/admin/finance/reports/pnl?financial_year=2026-27&quarter=4')
            ->assertOk()
            ->assertJsonPath('summary.recognizedRevenue', '0.00');
    }

    public function test_ledger_export_uses_indian_date_and_number_format(): void
    {
        $superAdmin = $this->superAdmin();
        $account = $this->account();

        $this->postTransaction($superAdmin, $account, FinanceTransaction::CATEGORY_OPERATING_EXPENSE, '100000.00', '2026-11-05');

        $response = $this->actingAs($superAdmin, 'sanctum')
            ->get('/api/admin/finance/reports/ledger?from=2026-11-01&to=2026-11-30&format=csv')
            ->assertOk();

        $content = $response->streamedContent();

        $this->assertStringContainsString('05/11/2026', $content);
        $this->assertStringContainsString('1,00,000.00', $content);
        $this->assertStringContainsString('Amount (₹)', $content);
    }

    public function test_report_period_and_format_are_validated(): void
    {
        $superAdmin = $this->superAdmin();

        $this->actingAs($superAdmin, 'sanctum')
            ->getJson('/api/admin/finance/reports/pnl?from=2026-11-30&to=2026-11-01')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('to');

        $this->actingAs($superAdmin, 'sanctum')
            ->getJson('/api/admin/finance/reports/pnl?format=xlsx')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('format');
    }
}
