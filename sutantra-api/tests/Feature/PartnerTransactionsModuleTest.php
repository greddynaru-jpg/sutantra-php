<?php

namespace Tests\Feature;

use App\Models\ExpenseCategory;
use App\Models\ExpensePayment;
use App\Models\FinanceAccount;
use App\Models\Partner;
use App\Models\PartnerExpense;
use App\Models\PartnerTransaction;
use App\Models\PartnerTransactionPayment;
use App\Models\PartnerTransactionType;
use App\Models\User;
use App\Services\Finance\PartnerTransactionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * End-to-end coverage for the centralized Partner Transactions module.
 *
 * Contributions, withdrawals and reimbursements share one API surface. These
 * tests exercise every workflow, numbering, approval identity, payment limits,
 * reimbursement eligibility and the guarantee that no finance ledger rows are
 * written by this module.
 */
class PartnerTransactionsModuleTest extends TestCase
{
    use RefreshDatabase;

    private int $sequence = 0;

    private User $admin;

    private User $partnerAUser;

    private User $partnerBUser;

    private Partner $partnerA;

    private Partner $partnerB;

    private FinanceAccount $account;

    private ExpenseCategory $category;

    protected function setUp(): void
    {
        parent::setUp();

        foreach ([
            ['code' => PartnerTransactionService::TYPE_CONTRIBUTION, 'name' => 'Partner Contribution', 'direction' => 'IN'],
            ['code' => PartnerTransactionService::TYPE_WITHDRAWAL, 'name' => 'Partner Withdrawal', 'direction' => 'OUT'],
            ['code' => PartnerTransactionService::TYPE_REIMBURSEMENT, 'name' => 'Partner Reimbursement', 'direction' => 'OUT'],
        ] as $type) {
            PartnerTransactionType::updateOrCreate(
                ['code' => $type['code']],
                ['name' => $type['name'], 'direction' => $type['direction'], 'is_active' => true]
            );
        }

        $this->admin = User::factory()->create([
            'role' => User::ROLE_ADMIN,
            'phone' => '9100000000',
            'is_active' => true,
        ]);

        $this->partnerAUser = User::factory()->create([
            'role' => User::ROLE_ADMIN,
            'phone' => '9100000001',
            'is_active' => true,
        ]);

        $this->partnerBUser = User::factory()->create([
            'role' => User::ROLE_ADMIN,
            'phone' => '9100000002',
            'is_active' => true,
        ]);

        $this->partnerA = Partner::create([
            'partner_code' => 'PTN-TEST-A',
            'name' => 'Partner Alpha',
            'user_id' => $this->partnerAUser->id,
            'phone' => '9100000001',
            'status' => Partner::STATUS_ACTIVE,
        ]);

        $this->partnerB = Partner::create([
            'partner_code' => 'PTN-TEST-B',
            'name' => 'Partner Beta',
            'user_id' => $this->partnerBUser->id,
            'phone' => '9100000002',
            'status' => Partner::STATUS_ACTIVE,
        ]);

        $this->account = FinanceAccount::create([
            'name' => 'Partner Transactions Bank',
            'type' => FinanceAccount::TYPE_BANK,
            'opening_balance' => '100000.00',
            'currency' => 'INR',
            'is_active' => true,
            'created_by' => $this->admin->id,
        ]);

        $this->category = ExpenseCategory::query()
            ->where('expense_type', 'partner')
            ->where('is_active', true)
            ->first()
            ?? ExpenseCategory::create([
                'name' => 'Partner Transactions Test',
                'expense_type' => 'partner',
                'is_active' => true,
            ]);
    }

    private function contribution(array $overrides = [])
    {
        return $this->actingAs($this->admin, 'sanctum')->postJson(
            '/api/admin/finance/partner-transactions/contributions',
            array_merge([
                'partner_id' => $this->partnerA->id,
                'amount' => '1000.00',
                'transaction_date' => '2026-12-02',
                'description' => 'Test contribution',
            ], $overrides)
        );
    }

    private function withdrawal(array $overrides = [])
    {
        return $this->actingAs($this->admin, 'sanctum')->postJson(
            '/api/admin/finance/partner-transactions/withdrawals',
            array_merge([
                'partner_id' => $this->partnerA->id,
                'amount' => '700.00',
                'transaction_date' => '2026-12-02',
                'description' => 'Test withdrawal',
            ], $overrides)
        );
    }

    private function reimbursement(Partner $partner, array $overrides = [])
    {
        return $this->actingAs($this->admin, 'sanctum')->postJson(
            '/api/admin/finance/partner-transactions/reimbursements',
            array_merge([
                'partner_id' => $partner->id,
                'amount' => '400.00',
                'transaction_date' => '2026-12-02',
                'payment_method' => 'UPI',
                'account_id' => $this->account->id,
                'transaction_reference' => 'REIMB-'.(++$this->sequence),
                'description' => 'Test reimbursement',
            ], $overrides)
        );
    }

    private function pay(PartnerTransaction $transaction, array $overrides = [], ?User $actor = null)
    {
        return $this->actingAs($actor ?? $this->admin, 'sanctum')->postJson(
            '/api/admin/finance/partner-transactions/'.$transaction->id.'/payments',
            array_merge([
                'amount' => '100.00',
                'payment_date' => '2026-12-02',
                'payment_method' => 'UPI',
                'account_id' => $this->account->id,
                'transaction_reference' => 'TXN-'.(++$this->sequence),
            ], $overrides)
        );
    }

    private function approvedExpense(
        ?Partner $partner = null,
        string $amount = '1000.00',
        array $overrides = []
    ): PartnerExpense {
        $this->sequence++;

        return PartnerExpense::create(array_merge([
            'expense_number' => 'EXP-PTX-'.str_pad((string) $this->sequence, 6, '0', STR_PAD_LEFT),
            'expense_type' => 'partner',
            'category_id' => $this->category->id,
            'partner_id' => ($partner ?? $this->partnerA)->id,
            'expense_date' => '2026-12-01',
            'description' => 'Partner-funded test expense',
            'amount' => $amount,
            'status' => PartnerExpense::STATUS_APPROVED,
            'created_by' => $this->admin->id,
            'posting_status' => PartnerExpense::POSTING_POSTED,
            'is_test' => false,
        ], $overrides));
    }

    private function expensePayment(
        PartnerExpense $expense,
        string $amount,
        string $paidBy = ExpensePayment::PAID_BY_PARTNER,
        string $status = ExpensePayment::STATUS_APPROVED
    ): ExpensePayment {
        return ExpensePayment::create([
            'expense_id' => $expense->id,
            'payment_date' => '2026-12-01',
            'amount' => $amount,
            'payment_method' => 'CASH',
            'paid_by' => $paidBy,
            'partner_id' => $paidBy === ExpensePayment::PAID_BY_PARTNER ? $expense->partner_id : null,
            'status' => $status,
            'created_by' => $this->admin->id,
            'approved_by' => $this->admin->id,
            'approved_at' => now(),
            'posting_status' => ExpensePayment::POSTING_POSTED,
            'is_test' => false,
        ]);
    }

    public function test_contribution_records_ptr_and_ptp_numbers_and_does_not_touch_finance_transactions(): void
    {
        $ledgerRows = DB::table('finance_transactions')->count();

        $response = $this->contribution([
            'amount' => '1500.50',
            'payment_amount' => '1500.50',
            'payment_date' => '2026-12-02',
            'payment_method' => 'BANK',
            'account_id' => $this->account->id,
        ]);

        $response->assertCreated()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.type', 'CONTRIBUTION')
            ->assertJsonPath('data.status', 'COMPLETED')
            ->assertJsonPath('data.amount', '1500.50')
            ->assertJsonPath('data.paidAmount', '1500.50')
            ->assertJsonPath('data.outstandingAmount', '0.00');

        $data = $response->json('data');
        $this->assertMatchesRegularExpression('/^PTR-\d{12}-[A-Z0-9]{4}$/', $data['transactionNumber']);
        $this->assertMatchesRegularExpression('/^PTP-\d{12}-[A-Z0-9]{4}$/', $data['payments'][0]['paymentNumber']);

        $this->assertDatabaseHas('partner_transactions', [
            'id' => $data['id'],
            'transaction_number' => $data['transactionNumber'],
        ]);
        $this->assertDatabaseHas('partner_transaction_payments', [
            'partner_transaction_id' => $data['id'],
            'payment_number' => $data['payments'][0]['paymentNumber'],
        ]);

        $summary = $this->actingAs($this->admin, 'sanctum')
            ->getJson('/api/admin/finance/partner-transactions?type=CONTRIBUTION')
            ->assertOk()
            ->assertJsonPath('data.summary.totalContributions', '1500.50')
            ->json('data.summary');

        $this->assertSame(0, $summary['pendingTransactions']);
        $this->assertSame($ledgerRows, DB::table('finance_transactions')->count());
    }

    public function test_contribution_payments_are_partial_and_cannot_overpay(): void
    {
        $created = $this->contribution(['amount' => '500.00'])->assertCreated();
        $this->assertSame('PENDING', $created->json('data.status'));

        $transaction = PartnerTransaction::findOrFail($created->json('data.id'));

        $first = $this->pay($transaction, ['amount' => '200.00'])->assertCreated();
        $this->assertSame('PARTIALLY_PAID', $first->json('data.transaction.status'));
        $this->assertSame('300.00', $first->json('data.transaction.outstandingAmount'));

        $this->pay($transaction, ['amount' => '301.00'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['amount']);

        $second = $this->pay($transaction, ['amount' => '300.00'])->assertCreated();
        $this->assertSame('COMPLETED', $second->json('data.transaction.status'));

        $this->pay($transaction, ['amount' => '1.00'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['status']);

        $before = PartnerTransaction::query()->count();
        $this->contribution([
            'amount' => '100.00',
            'payment_amount' => '150.00',
            'payment_method' => 'CASH',
            'account_id' => $this->account->id,
        ])->assertStatus(422)->assertJsonValidationErrors(['amount']);

        $this->assertSame($before, PartnerTransaction::query()->count());
    }

    public function test_withdrawal_needs_the_other_active_partner_and_keeps_an_audit_trail(): void
    {
        $ledgerRows = DB::table('finance_transactions')->count();

        $created = $this->withdrawal(['amount' => '700.00'])->assertCreated();
        $this->assertSame('PENDING', $created->json('data.status'));

        $transaction = PartnerTransaction::findOrFail($created->json('data.id'));

        $this->pay($transaction, ['amount' => '100.00'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['status']);

        $this->actingAs($this->partnerAUser, 'sanctum')
            ->postJson('/api/admin/finance/partner-transactions/'.$transaction->id.'/approve')
            ->assertStatus(422)
            ->assertJsonValidationErrors(['approval']);

        $this->actingAs($this->admin, 'sanctum')
            ->postJson('/api/admin/finance/partner-transactions/'.$transaction->id.'/approve')
            ->assertStatus(422)
            ->assertJsonValidationErrors(['approval']);

        $approved = $this->actingAs($this->partnerBUser, 'sanctum')
            ->postJson('/api/admin/finance/partner-transactions/'.$transaction->id.'/approve', [
                'comment' => 'Approved for payment',
            ])
            ->assertOk()
            ->assertJsonPath('data.status', 'APPROVED')
            ->assertJsonPath('data.approval.action', 'PARTNER_WITHDRAWAL_APPROVED')
            ->assertJsonPath('data.approval.reason', 'Approved for payment');

        $this->assertSame($this->partnerBUser->name, $approved->json('data.approval.actor'));
        $this->assertDatabaseHas('finance_audit_logs', [
            'action' => 'PARTNER_WITHDRAWAL_APPROVED',
            'entity_type' => 'partner_transaction',
            'entity_id' => $transaction->id,
        ]);

        $this->pay($transaction, ['amount' => '300.00'])->assertCreated();
        $completed = $this->pay($transaction, ['amount' => '400.00'])->assertCreated();
        $this->assertSame('COMPLETED', $completed->json('data.transaction.status'));

        $second = $this->withdrawal(['amount' => '250.00'])->assertCreated();
        $rejected = $this->actingAs($this->partnerBUser, 'sanctum')
            ->postJson('/api/admin/finance/partner-transactions/'.$second->json('data.id').'/reject', [
                'reason' => 'Cash is reserved',
            ])
            ->assertOk()
            ->assertJsonPath('data.status', 'REJECTED')
            ->assertJsonPath('data.approval.reason', 'Cash is reserved');

        $this->assertDatabaseHas('finance_audit_logs', [
            'action' => 'PARTNER_WITHDRAWAL_REJECTED',
            'entity_type' => 'partner_transaction',
            'entity_id' => $second->json('data.id'),
            'reason' => 'Cash is reserved',
        ]);

        $third = $this->withdrawal(['amount' => '99.00'])->assertCreated();
        $this->actingAs($this->partnerBUser, 'sanctum')
            ->postJson('/api/admin/finance/partner-transactions/'.$third->json('data.id').'/reject', [
                'reason' => '',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['reason']);

        $this->assertSame($ledgerRows, DB::table('finance_transactions')->count());
    }

    public function test_reimbursement_uses_partner_outstanding_balance_and_prevents_duplicates(): void
    {
        $ledgerRows = DB::table('finance_transactions')->count();
        $expense = $this->approvedExpense($this->partnerA, '1000.00');
        $this->expensePayment($expense, '1000.00');

        $this->reimbursement($this->partnerA, ['transaction_date' => ''])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['transaction_date']);
        $this->reimbursement($this->partnerA, ['payment_method' => 'CHEQUE'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['payment_method']);
        $this->reimbursement($this->partnerA, ['account_id' => 999999])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['account_id']);
        $this->reimbursement($this->partnerA, ['amount' => '1000.01'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['amount']);

        $requestId = 'reimbursement-request-'.(++$this->sequence);
        $created = $this->reimbursement($this->partnerA, [
            'amount' => '400.00',
            'request_id' => $requestId,
        ])->assertCreated()
            ->assertJsonPath('data.type', 'REIMBURSEMENT')
            ->assertJsonPath('data.status', 'COMPLETED')
            ->assertJsonPath('data.expenseId', null)
            ->assertJsonPath('data.amount', '400.00')
            ->assertJsonPath('data.paidAmount', '400.00')
            ->assertJsonPath('data.outstandingAmount', '0.00');

        $this->assertMatchesRegularExpression('/^PTR-\d{12}-[A-Z0-9]{4}$/', $created->json('data.transactionNumber'));
        $this->assertMatchesRegularExpression('/^PTP-\d{12}-[A-Z0-9]{4}$/', $created->json('data.payments.0.paymentNumber'));
        $this->assertSame(1, PartnerTransactionPayment::query()->count());

        // The request id prevents the same form submission from creating a
        // second parent transaction and payment.
        $this->reimbursement($this->partnerA, [
            'amount' => '10.00',
            'request_id' => $requestId,
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['request_id']);
        $this->assertSame(1, PartnerTransactionPayment::query()->count());

        $this->reimbursement($this->partnerA, ['amount' => '600.01'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['amount']);
        $this->reimbursement($this->partnerA, ['amount' => '600.00'])->assertCreated();
        $this->reimbursement($this->partnerA, ['amount' => '0.01'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['amount']);

        $this->assertDatabaseHas('partner_transactions', [
            'id' => $created->json('data.id'),
            'expense_id' => null,
            'status' => PartnerTransactionService::STATUS_COMPLETED,
        ]);
        $this->assertDatabaseHas('expenses', [
            'id' => $expense->id,
            'status' => PartnerExpense::STATUS_APPROVED,
            'amount' => '1000.00',
        ]);
        $this->assertSame($ledgerRows, DB::table('finance_transactions')->count());
    }

    public function test_payment_requires_an_active_account_and_a_known_method(): void
    {
        $inactiveAccount = FinanceAccount::create([
            'name' => 'Closed Bank',
            'type' => FinanceAccount::TYPE_BANK,
            'opening_balance' => '0.00',
            'currency' => 'INR',
            'is_active' => false,
            'created_by' => $this->admin->id,
        ]);

        $created = $this->contribution(['amount' => '100.00'])->assertCreated();
        $transaction = PartnerTransaction::findOrFail($created->json('data.id'));

        $this->pay($transaction, ['account_id' => $inactiveAccount->id])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['account_id']);

        $this->pay($transaction, ['payment_method' => 'CHEQUE'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['payment_method']);

        $this->pay($transaction, ['amount' => '100.00'])->assertCreated();
    }

    public function test_summary_and_partner_history_follow_filters(): void
    {
        $expense = $this->approvedExpense($this->partnerA, '1000.00');
        $this->expensePayment($expense, '1000.00');

        $this->contribution([
            'amount' => '1000.00',
            'payment_amount' => '1000.00',
            'payment_method' => 'CASH',
            'account_id' => $this->account->id,
            'transaction_date' => '2026-12-02',
        ])->assertCreated();

        $this->withdrawal([
            'amount' => '500.00',
            'transaction_date' => '2026-12-03',
        ])->assertCreated();

        $this->reimbursement($this->partnerA, [
            'amount' => '300.00',
            'transaction_date' => '2026-12-04',
        ])->assertCreated();

        $this->actingAs($this->admin, 'sanctum')
            ->getJson('/api/admin/finance/partner-transactions')
            ->assertOk()
            ->assertJsonPath('data.summary.totalContributions', '1000.00')
            ->assertJsonPath('data.summary.totalWithdrawals', '500.00')
            ->assertJsonPath('data.summary.totalReimbursements', '300.00');

        $history = $this->actingAs($this->admin, 'sanctum')
            ->getJson('/api/admin/finance/partner-transactions/partner-history?partner_id='.$this->partnerA->id)
            ->assertOk()
            ->assertJsonPath('data.summary.totalContributions', '1000.00')
            ->assertJsonPath('data.summary.totalWithdrawals', '500.00')
            ->assertJsonPath('data.summary.totalReimbursements', '300.00');

        $partners = collect($history->json('data.partners'));
        $this->assertTrue($partners->every(fn (array $partner) => (int) $partner['id'] === $this->partnerA->id));

        $alpha = $partners->firstWhere('id', $this->partnerA->id);
        $this->assertSame('1000.00', $alpha['totals']['contribution']);
        $this->assertSame('500.00', $alpha['totals']['withdrawal']);
        $this->assertSame('300.00', $alpha['totals']['reimbursement']);
        $this->assertSame('1000.00', $alpha['totals']['received']);

        $this->actingAs($this->admin, 'sanctum')
            ->getJson('/api/admin/finance/partner-transactions/partner-history?partner_id='.$this->partnerA->id.'&status=COMPLETED')
            ->assertOk()
            ->assertJsonPath('data.summary.totalContributions', '1000.00')
            ->assertJsonPath('data.summary.totalWithdrawals', '0.00')
            ->assertJsonPath('data.summary.totalReimbursements', '300.00');

        $dateFiltered = $this->actingAs($this->admin, 'sanctum')
            ->getJson('/api/admin/finance/partner-transactions/partner-history?partner_id='.$this->partnerA->id.'&from=2026-12-03&to=2026-12-03')
            ->assertOk()
            ->assertJsonPath('data.summary.totalContributions', '0.00')
            ->assertJsonPath('data.summary.totalWithdrawals', '500.00')
            ->assertJsonPath('data.summary.totalReimbursements', '0.00');

        $filteredAlpha = collect($dateFiltered->json('data.partners'))->firstWhere('id', $this->partnerA->id);
        $this->assertSame('0.00', $filteredAlpha['totals']['contribution']);
        $this->assertSame('500.00', $filteredAlpha['totals']['withdrawal']);

        $this->actingAs($this->admin, 'sanctum')
            ->getJson('/api/admin/finance/partner-transactions?search=PTR-')
            ->assertOk()
            ->assertJsonPath('meta.total', 3);

        $this->actingAs($this->admin, 'sanctum')
            ->getJson('/api/admin/finance/partner-transactions?type=REIMBURSEMENT')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.transactions.0.type', 'REIMBURSEMENT');
    }

    public function test_partner_history_combines_search_filters_and_pagination(): void
    {
        $this->contribution([
            'amount' => '1000.00',
            'transaction_date' => '2026-12-02',
            'description' => 'Alpha contribution search token',
        ])->assertCreated();

        $this->withdrawal([
            'amount' => '500.00',
            'transaction_date' => '2026-12-03',
            'description' => 'Alpha withdrawal search token',
        ])->assertCreated();

        $this->contribution([
            'partner_id' => $this->partnerB->id,
            'amount' => '900.00',
            'transaction_date' => '2026-12-02',
            'description' => 'Beta contribution search token',
        ])->assertCreated();

        // Combined partner, type, date and text filters are all applied.
        $combined = $this->actingAs($this->admin, 'sanctum')
            ->getJson('/api/admin/finance/partner-transactions/partner-history?'
                .'partner_id='.$this->partnerA->id
                .'&type=CONTRIBUTION'
                .'&from=2026-12-01&to=2026-12-03'
                .'&search='.urlencode('Alpha contribution'))
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.transactions.0.type', 'CONTRIBUTION')
            ->assertJsonPath('data.transactions.0.partnerId', $this->partnerA->id);

        $partners = collect($combined->json('data.partners'));
        $this->assertTrue($partners->every(fn (array $partner) => (int) $partner['id'] === $this->partnerA->id));

        $alpha = $partners->firstWhere('id', $this->partnerA->id);
        $this->assertSame('1000.00', $alpha['totals']['contribution']);
        $this->assertSame('0.00', $alpha['totals']['withdrawal']);

        // Either date bound works on its own and is combined with search.
        $this->actingAs($this->admin, 'sanctum')
            ->getJson('/api/admin/finance/partner-transactions/partner-history?to=2026-12-02&search='.urlencode('Alpha'))
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.transactions.0.transactionDate', '2026-12-02');

        $this->actingAs($this->admin, 'sanctum')
            ->getJson('/api/admin/finance/partner-transactions/partner-history?from=2026-12-03&search='.urlencode('Alpha'))
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.transactions.0.transactionDate', '2026-12-03');

        // Search stays applied while paginating; newest transaction is first.
        $pageOne = $this->actingAs($this->admin, 'sanctum')
            ->getJson('/api/admin/finance/partner-transactions/partner-history?search='.urlencode('Alpha').'&per_page=1&page=1')
            ->assertOk()
            ->assertJsonPath('meta.total', 2)
            ->assertJsonPath('meta.perPage', 1)
            ->assertJsonPath('meta.currentPage', 1);

        $this->assertCount(1, $pageOne->json('data.transactions'));
        $this->assertSame('2026-12-03', $pageOne->json('data.transactions.0.transactionDate'));

        $pageTwo = $this->actingAs($this->admin, 'sanctum')
            ->getJson('/api/admin/finance/partner-transactions/partner-history?search='.urlencode('Alpha').'&per_page=1&page=2')
            ->assertOk()
            ->assertJsonPath('meta.total', 2)
            ->assertJsonPath('meta.currentPage', 2);

        $this->assertCount(1, $pageTwo->json('data.transactions'));
        $this->assertSame('2026-12-02', $pageTwo->json('data.transactions.0.transactionDate'));
    }

    public function test_reimbursement_summary_payment_history_filters_and_cancellation(): void
    {
        $ledgerRows = DB::table('finance_transactions')->count();

        // Expense amounts deliberately differ from the partner-paid amounts.
        $expenseA = $this->approvedExpense($this->partnerA, '3000.00');
        $expenseAPartiallyPaid = $this->approvedExpense($this->partnerA, '500.00');
        $expenseB = $this->approvedExpense($this->partnerB, '1000.00');

        // Two payments on one expense must be summed as two actual payments,
        // not replaced by the expense amount or duplicated by later joins.
        $this->expensePayment($expenseA, '400.00');
        $this->expensePayment($expenseA, '600.00');
        $this->expensePayment($expenseAPartiallyPaid, '200.00');
        $this->expensePayment($expenseB, '700.00');

        // Business, pending, rejected and rejected-expense payments are invalid.
        $this->expensePayment($expenseA, '100.00', ExpensePayment::PAID_BY_BUSINESS);
        $this->expensePayment($expenseA, '25.00', ExpensePayment::PAID_BY_PARTNER, ExpensePayment::STATUS_PENDING);
        $this->expensePayment($expenseA, '50.00', ExpensePayment::PAID_BY_PARTNER, ExpensePayment::STATUS_REJECTED);
        $rejectedExpense = $this->approvedExpense($this->partnerA, '900.00', [
            'status' => PartnerExpense::STATUS_REJECTED,
        ]);
        $this->expensePayment($rejectedExpense, '400.00');

        $first = $this->reimbursement($this->partnerA, [
            'amount' => '600.00',
            'transaction_date' => '2026-12-02',
        ])->assertCreated();
        $second = $this->reimbursement($this->partnerA, [
            'amount' => '400.00',
            'transaction_date' => '2026-12-03',
        ])->assertCreated();
        $third = $this->reimbursement($this->partnerB, [
            'amount' => '100.00',
            'transaction_date' => '2026-12-04',
        ])->assertCreated();

        $summary = $this->actingAs($this->admin, 'sanctum')
            ->getJson('/api/admin/finance/partner-transactions/reimbursement-summary')
            ->assertOk()
            ->assertJsonPath('data.summary.totalEligibleAmount', '1900.00')
            ->assertJsonPath('data.summary.totalReimbursedAmount', '1100.00')
            ->assertJsonPath('data.summary.outstandingReimbursement', '800.00');

        $partners = collect($summary->json('data.partners'));
        $alpha = $partners->firstWhere('id', $this->partnerA->id);
        $beta = $partners->firstWhere('id', $this->partnerB->id);

        $this->assertSame('1200.00', $alpha['totalEligibleAmount']);
        $this->assertSame('1000.00', $alpha['totalReimbursedAmount']);
        $this->assertSame('200.00', $alpha['outstandingReimbursement']);
        $this->assertSame('700.00', $beta['totalEligibleAmount']);
        $this->assertSame('100.00', $beta['totalReimbursedAmount']);
        $this->assertSame('600.00', $beta['outstandingReimbursement']);

        // History shows both partners by default and supports pagination.
        $payments = $this->actingAs($this->admin, 'sanctum')
            ->getJson('/api/admin/finance/partner-transactions/reimbursements/payments?per_page=2')
            ->assertOk()
            ->assertJsonPath('meta.total', 3)
            ->assertJsonPath('meta.lastPage', 2);
        $this->assertCount(2, $payments->json('data'));

        $secondPage = $this->actingAs($this->admin, 'sanctum')
            ->getJson('/api/admin/finance/partner-transactions/reimbursements/payments?per_page=2&page=2')
            ->assertOk();
        $this->assertCount(1, $secondPage->json('data'));

        $all = $this->actingAs($this->admin, 'sanctum')
            ->getJson('/api/admin/finance/partner-transactions/reimbursements/payments')
            ->assertOk()
            ->assertJsonPath('meta.total', 3);
        $this->assertSame(
            [$this->partnerB->name, $this->partnerA->name, $this->partnerA->name],
            array_column($all->json('data'), 'partnerName')
        );

        $paymentNumber = $first->json('data.payments.0.paymentNumber');
        $this->actingAs($this->admin, 'sanctum')
            ->getJson('/api/admin/finance/partner-transactions/reimbursements/payments?partner_id='.$this->partnerA->id)
            ->assertOk()
            ->assertJsonPath('meta.total', 2);

        $this->actingAs($this->admin, 'sanctum')
            ->getJson('/api/admin/finance/partner-transactions/reimbursements/payments?from=2026-12-03&to=2026-12-03')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.paymentNumber', $second->json('data.payments.0.paymentNumber'));

        $this->actingAs($this->admin, 'sanctum')
            ->getJson('/api/admin/finance/partner-transactions/reimbursements/payments?payment_number='.urlencode($paymentNumber))
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.paymentNumber', $paymentNumber)
            ->assertJsonPath('data.0.status', 'COMPLETED');

        $this->actingAs($this->admin, 'sanctum')
            ->getJson(
                '/api/admin/finance/partner-transactions/reimbursements/payments?partner_id='.$this->partnerA->id
                .'&from=2026-12-02&to=2026-12-02&payment_number='.urlencode($paymentNumber)
            )
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.paymentNumber', $paymentNumber);

        // Cancelling the selected PTP keeps the row for history, restores the
        // partner balance, and excludes it from reimbursed totals.
        $paymentId = $first->json('data.payments.0.id');
        $this->actingAs($this->admin, 'sanctum')
            ->postJson('/api/admin/finance/partner-transactions/reimbursements/payments/'.$paymentId.'/cancel', [
                'reason' => 'Recorded against the wrong account',
            ])
            ->assertOk()
            ->assertJsonPath('data.status', 'CANCELLED');

        $cancelledSummary = $this->actingAs($this->admin, 'sanctum')
            ->getJson('/api/admin/finance/partner-transactions/reimbursement-summary')
            ->assertOk()
            ->assertJsonPath('data.summary.totalReimbursedAmount', '500.00')
            ->assertJsonPath('data.summary.outstandingReimbursement', '1400.00');
        $cancelledAlpha = collect($cancelledSummary->json('data.partners'))->firstWhere('id', $this->partnerA->id);
        $this->assertSame('400.00', $cancelledAlpha['totalReimbursedAmount']);
        $this->assertSame('800.00', $cancelledAlpha['outstandingReimbursement']);

        $cancelledRow = collect($this->actingAs($this->admin, 'sanctum')
            ->getJson('/api/admin/finance/partner-transactions/reimbursements/payments')
            ->assertOk()
            ->assertJsonPath('meta.total', 3)
            ->json('data'))
            ->firstWhere('paymentNumber', $paymentNumber);
        $this->assertSame('CANCELLED', $cancelledRow['status']);
        $this->assertFalse($cancelledRow['canCancel']);

        $this->actingAs($this->admin, 'sanctum')
            ->postJson('/api/admin/finance/partner-transactions/reimbursements/payments/'.$paymentId.'/cancel', [
                'reason' => 'Already cancelled',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['payment']);

        // The restored outstanding balance can be reimbursed again.
        $this->reimbursement($this->partnerA, ['amount' => '800.01'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['amount']);
        $this->reimbursement($this->partnerA, ['amount' => '800.00'])->assertCreated();

        $this->actingAs($this->admin, 'sanctum')
            ->getJson('/api/admin/finance/partner-transactions/reimbursement-summary')
            ->assertOk()
            ->assertJsonPath('data.summary.totalReimbursedAmount', '1300.00')
            ->assertJsonPath('data.summary.outstandingReimbursement', '600.00');

        $this->assertSame($ledgerRows, DB::table('finance_transactions')->count());
        $this->assertDatabaseHas('expenses', [
            'id' => $expenseA->id,
            'status' => PartnerExpense::STATUS_APPROVED,
            'amount' => '3000.00',
        ]);
        $this->assertSame(4, PartnerTransactionPayment::query()->count());
    }

    public function test_inactive_partner_cannot_be_used_for_new_transactions(): void
    {
        $inactive = Partner::create([
            'partner_code' => 'PTN-TEST-INACTIVE',
            'name' => 'Inactive Partner',
            'phone' => '9100000003',
            'status' => Partner::STATUS_INACTIVE,
        ]);

        $this->contribution(['partner_id' => $inactive->id])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['partner_id']);
    }
}
