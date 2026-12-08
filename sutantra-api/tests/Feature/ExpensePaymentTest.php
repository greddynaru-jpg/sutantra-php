<?php

namespace Tests\Feature;

use App\Models\ExpenseCategory;
use App\Models\ExpensePayment;
use App\Models\FinanceAccount;
use App\Models\FinanceAuditLog;
use App\Models\FinanceTransaction;
use App\Models\Partner;
use App\Models\PartnerExpense;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Expense Payments lifecycle: approved expenses only, integer-safe totals,
 * partial/multiple payments, payer identification, idempotency, posting and
 * reversal. No other module table or workflow is modified by this suite.
 */
class ExpensePaymentTest extends TestCase
{
    use RefreshDatabase;

    private int $sequence = 0;

    protected function setUp(): void
    {
        parent::setUp();
    }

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
        $this->sequence++;

        return Partner::create([
            'name' => $name,
            'partner_code' => 'EPP-'.str_pad((string) $this->sequence, 6, '0', STR_PAD_LEFT),
            'user_id' => null,
            'phone' => '9'.str_pad((string) (910000000 + $this->sequence), 9, '0', STR_PAD_LEFT),
            'status' => Partner::STATUS_ACTIVE,
        ]);
    }

    private function account(): FinanceAccount
    {
        return FinanceAccount::firstOrCreate(
            ['name' => 'Expense Payment Bank'],
            [
                'type' => FinanceAccount::TYPE_BANK,
                'opening_balance' => '5000.00',
                'currency' => 'INR',
                'is_active' => true,
            ]
        );
    }

    private function category(): ExpenseCategory
    {
        return ExpenseCategory::query()
            ->where('expense_type', 'partner')
            ->where('is_active', true)
            ->firstOrFail();
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function approvedExpense(
        Partner $partner,
        User $actor,
        string $amount = '250.00',
        array $overrides = [],
        bool $linkSubmitter = true
    ): PartnerExpense {
        // The submitter is resolved from expenses.created_by through the
        // existing unique partners.user_id relationship.
        if ($linkSubmitter) {
            $partner->update(['user_id' => $actor->id]);
        }

        return PartnerExpense::create(array_merge([
            'expense_number' => 'EXP-'.Str::upper(Str::random(10)),
            'expense_type' => 'partner',
            'category_id' => $this->category()->id,
            'partner_id' => $partner->id,
            'expense_date' => '2026-11-10',
            'description' => 'Courier charges paid by partner',
            'amount' => $amount,
            'status' => PartnerExpense::STATUS_APPROVED,
            'created_by' => $actor->id,
            'posting_status' => PartnerExpense::POSTING_POSTED,
            'is_test' => false,
        ], $overrides));
    }

    /**
     * An expense whose created_by user has no linked partner is treated as
     * business-submitted; BUSINESS remains its valid payer.
     *
     * @param  array<string, mixed>  $overrides
     */
    private function businessSubmittedExpense(
        User $actor,
        string $amount = '250.00',
        array $overrides = []
    ): PartnerExpense {
        $partner = $this->partner('Business Partner');

        return $this->approvedExpense($partner, $actor, $amount, $overrides, false);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function postPayment(User $actor, PartnerExpense $expense, array $overrides = []): TestResponse
    {
        return $this->actingAs($actor, 'sanctum')->postJson(
            '/api/admin/finance/expense-payments',
            array_merge([
                'expense_id' => $expense->id,
                'payment_date' => '2026-11-10',
                'amount' => '100.00',
                'payment_method' => 'UPI',
                'transaction_reference' => 'TXN-'.Str::upper(Str::random(6)),
                'paid_by' => ExpensePayment::PAID_BY_PARTNER,
                'partner_id' => $expense->partner_id,
                'account_id' => $this->account()->id,
            ], $overrides)
        );
    }

    private function detail(User $actor, PartnerExpense $expense): TestResponse
    {
        return $this->actingAs($actor, 'sanctum')
            ->getJson('/api/admin/finance/expense-payments/expenses/'.$expense->id);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function rawPayment(PartnerExpense $expense, User $actor, string $status, string $amount, array $overrides = []): ExpensePayment
    {
        return ExpensePayment::create(array_merge([
            'expense_id' => $expense->id,
            'payment_date' => '2026-11-10',
            'amount' => $amount,
            'payment_method' => 'CASH',
            'paid_by' => ExpensePayment::PAID_BY_PARTNER,
            'partner_id' => $expense->partner_id,
            'status' => $status,
            'created_by' => $actor->id,
            'approved_by' => $status === ExpensePayment::STATUS_APPROVED ? $actor->id : null,
            'approved_at' => $status === ExpensePayment::STATUS_APPROVED ? now() : null,
            'posting_status' => $status === ExpensePayment::STATUS_APPROVED
                ? ExpensePayment::POSTING_POSTED
                : ExpensePayment::POSTING_PENDING,
            'is_test' => false,
        ], $overrides));
    }

    public function test_index_shows_only_approved_expenses_with_payment_summary(): void
    {
        $actor = $this->admin();
        $partner = $this->partner('Partner One');
        $this->approvedExpense($partner, $actor, '250.00');

        $pending = $this->approvedExpense($partner, $actor, '100.00', [
            'status' => PartnerExpense::STATUS_PENDING,
        ]);
        $this->assertTrue($pending->exists);

        $response = $this->actingAs($actor, 'sanctum')
            ->getJson('/api/admin/finance/expense-payments')
            ->assertOk()
            ->assertJsonPath('summary.totalApprovedExpenses', 1)
            ->assertJsonPath('summary.totalPaid', '0.00')
            ->assertJsonPath('summary.totalOutstanding', '250.00')
            ->assertJsonPath('summary.unpaidExpenses', 1)
            ->assertJsonPath('summary.partiallyPaidExpenses', 0)
            ->assertJsonPath('data.0.paymentStatus', 'UNPAID')
            ->assertJsonPath('data.0.approvedAmount', '250.00')
            ->assertJsonPath('data.0.amountPaid', '0.00')
            ->assertJsonPath('data.0.outstandingAmount', '250.00');

        $this->assertSame(1, $response->json('meta.total'));
    }

    public function test_partial_and_multiple_payments_update_totals_and_history(): void
    {
        $actor = $this->superAdmin();
        $partner = $this->partner('Partner One');
        $account = $this->account();
        $expense = $this->approvedExpense($partner, $actor, '250.00');

        $first = $this->postPayment($actor, $expense, [
            'amount' => '100.00',
            'account_id' => $account->id,
            'paid_by' => ExpensePayment::PAID_BY_PARTNER,
            'partner_id' => $partner->id,
        ])->assertCreated()
            ->assertJsonPath('data.status', ExpensePayment::STATUS_APPROVED)
            ->assertJsonPath('data.paidBy', 'PARTNER')
            ->assertJsonPath('data.postingStatus', ExpensePayment::POSTING_POSTED);

        $this->detail($actor, $expense)
            ->assertOk()
            ->assertJsonPath('data.amountPaid', '100.00')
            ->assertJsonPath('data.outstandingAmount', '150.00')
            ->assertJsonPath('data.paymentStatus', 'PARTIAL')
            ->assertJsonCount(1, 'data.payments');

        $second = $this->postPayment($actor, $expense, [
            'amount' => '75.00',
            'account_id' => $account->id,
            'paid_by' => ExpensePayment::PAID_BY_PARTNER,
            'partner_id' => $partner->id,
        ])->assertCreated()
            ->assertJsonPath('data.paidBy', 'PARTNER')
            ->assertJsonPath('data.partnerId', $partner->id)
            ->assertJsonPath('data.accountId', null);

        $detail = $this->detail($actor, $expense)
            ->assertOk()
            ->assertJsonPath('data.amountPaid', '175.00')
            ->assertJsonPath('data.outstandingAmount', '75.00')
            ->assertJsonPath('data.paymentStatus', 'PARTIAL')
            ->assertJsonCount(2, 'data.payments')
            ->assertJsonPath('data.payments.0.paidBy', 'PARTNER')
            ->assertJsonPath('data.payments.1.paidBy', 'PARTNER');

        $this->assertNotSame($first->json('data.id'), $second->json('data.id'));
        $this->assertSame(2, ExpensePayment::query()->count());
        $this->assertSame(2, FinanceTransaction::query()
            ->where('category', FinanceTransaction::CATEGORY_PARTNER_EXPENSE_SETTLEMENT)
            ->count());
        $this->assertSame(0, FinanceTransaction::query()
            ->whereIn('category', [
                FinanceTransaction::CATEGORY_PARTNER_EXPENSE_ACCRUAL,
                FinanceTransaction::CATEGORY_PARTNER_EXPENSE_PAYABLE,
            ])->count());
        $this->assertSame(2, FinanceAuditLog::query()
            ->where('entity_type', 'expense_payment')
            ->where('action', 'EXPENSE_PAYMENT_RECORDED')
            ->count());
    }

    public function test_full_payment_marks_expense_paid_and_blocks_overpayment(): void
    {
        $actor = $this->admin();
        $partner = $this->partner('Partner One');
        $account = $this->account();
        $expense = $this->approvedExpense($partner, $actor, '250.00');

        $this->postPayment($actor, $expense, ['amount' => '200.00', 'account_id' => $account->id])->assertCreated();
        $this->detail($actor, $expense)
            ->assertOk()
            ->assertJsonPath('data.amountPaid', '200.00')
            ->assertJsonPath('data.outstandingAmount', '50.00');

        $this->postPayment($actor, $expense, ['amount' => '50.00', 'account_id' => $account->id])->assertCreated();
        $this->detail($actor, $expense)
            ->assertOk()
            ->assertJsonPath('data.amountPaid', '250.00')
            ->assertJsonPath('data.outstandingAmount', '0.00')
            ->assertJsonPath('data.paymentStatus', 'PAID');

        $this->postPayment($actor, $expense, ['amount' => '1.00', 'account_id' => $account->id])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('amount');

        $this->assertSame(2, ExpensePayment::query()->count());
        $this->assertSame(2, FinanceTransaction::query()
            ->where('category', FinanceTransaction::CATEGORY_PARTNER_EXPENSE_SETTLEMENT)
            ->count());
    }

    public function test_pending_and_rejected_payments_do_not_count_towards_paid_total(): void
    {
        $actor = $this->admin();
        $partner = $this->partner('Partner One');
        $expense = $this->approvedExpense($partner, $actor, '250.00');

        $this->rawPayment($expense, $actor, ExpensePayment::STATUS_PENDING, '100.00');
        $this->rawPayment($expense, $actor, ExpensePayment::STATUS_REJECTED, '50.00');

        $this->detail($actor, $expense)
            ->assertOk()
            ->assertJsonPath('data.amountPaid', '0.00')
            ->assertJsonPath('data.outstandingAmount', '250.00')
            ->assertJsonPath('data.paymentStatus', 'UNPAID')
            ->assertJsonCount(2, 'data.payments')
            ->assertJsonPath('data.payments.0.status', 'REJECTED')
            ->assertJsonPath('data.payments.1.status', 'PENDING');

        $account = $this->account();
        $this->postPayment($actor, $expense, ['amount' => '100.00', 'account_id' => $account->id])->assertCreated();

        $this->detail($actor, $expense)
            ->assertOk()
            ->assertJsonPath('data.amountPaid', '100.00')
            ->assertJsonPath('data.outstandingAmount', '150.00')
            ->assertJsonPath('data.paymentStatus', 'PARTIAL');
    }

    public function test_payer_specific_fields_are_required_and_recorded(): void
    {
        $actor = $this->admin();
        $partner = $this->partner('Partner One');
        $otherPartner = $this->partner('Partner Two');
        $account = $this->account();
        $expense = $this->approvedExpense($partner, $actor, '250.00');

        $this->postPayment($actor, $expense, [
            'paid_by' => ExpensePayment::PAID_BY_PARTNER,
            'partner_id' => null,
            'account_id' => $account->id,
        ])->assertUnprocessable()->assertJsonValidationErrors('partner_id');

        // The existing account requirement still fires first when no account is given.
        $this->postPayment($actor, $expense, [
            'paid_by' => ExpensePayment::PAID_BY_BUSINESS,
            'partner_id' => null,
            'account_id' => null,
        ])->assertUnprocessable()->assertJsonValidationErrors('account_id');

        // Another partner can never fund this expense's PARTNER payment.
        $this->postPayment($actor, $expense, [
            'paid_by' => ExpensePayment::PAID_BY_PARTNER,
            'partner_id' => $otherPartner->id,
            'account_id' => $account->id,
            'amount' => '50.00',
        ])->assertUnprocessable()->assertJsonValidationErrors('partner_id');

        $this->postPayment($actor, $expense, [
            'paid_by' => ExpensePayment::PAID_BY_PARTNER,
            'partner_id' => $partner->id,
            'account_id' => $account->id,
            'amount' => '50.00',
        ])->assertCreated()
            ->assertJsonPath('data.paidBy', 'PARTNER')
            ->assertJsonPath('data.partnerId', $partner->id);

        // BUSINESS remains available only for business-submitted expenses.
        $businessActor = $this->admin();
        $businessExpense = $this->businessSubmittedExpense($businessActor, '250.00');
        $this->postPayment($businessActor, $businessExpense, [
            'paid_by' => ExpensePayment::PAID_BY_BUSINESS,
            'partner_id' => null,
            'account_id' => $account->id,
            'amount' => '50.00',
        ])->assertCreated()
            ->assertJsonPath('data.paidBy', 'BUSINESS')
            ->assertJsonPath('data.partnerId', null)
            ->assertJsonPath('data.accountId', $account->id);

        $this->assertTrue(FinanceTransaction::query()
            ->where('category', FinanceTransaction::CATEGORY_PARTNER_EXPENSE_SETTLEMENT)
            ->where('amount', '50.00')
            ->where('partner_id', $partner->id)
            ->exists());
    }

    public function test_reversal_posts_compensating_transaction_and_restores_outstanding(): void
    {
        $actor = $this->superAdmin();
        $partner = $this->partner('Partner One');
        $account = $this->account();
        $expense = $this->approvedExpense($partner, $actor, '250.00');

        $payment = $this->postPayment($actor, $expense, [
            'amount' => '250.00',
            'account_id' => $account->id,
        ])->assertCreated()->json('data');

        $this->detail($actor, $expense)
            ->assertOk()
            ->assertJsonPath('data.paymentStatus', 'PAID')
            ->assertJsonPath('data.outstandingAmount', '0.00');

        $reversalResponse = $this->actingAs($actor, 'sanctum')
            ->postJson('/api/admin/finance/expense-payments/'.$payment['id'].'/reverse', [
                'reason' => 'Wrong account selected',
            ])
            ->assertOk()
            ->assertJsonPath('data.status', ExpensePayment::STATUS_REJECTED)
            ->assertJsonPath('data.postingStatus', ExpensePayment::POSTING_REVERSED);

        $this->assertNotNull($reversalResponse->json('data.reversalTransactionId'));

        $this->detail($actor, $expense)
            ->assertOk()
            ->assertJsonPath('data.amountPaid', '0.00')
            ->assertJsonPath('data.outstandingAmount', '250.00')
            ->assertJsonPath('data.paymentStatus', 'UNPAID');

        $this->assertSame(1, FinanceTransaction::query()
            ->where('category', FinanceTransaction::CATEGORY_REVERSAL)
            ->count());
        $this->assertSame(1, FinanceAuditLog::query()
            ->where('entity_type', 'expense_payment')
            ->where('action', 'EXPENSE_PAYMENT_REVERSED')
            ->count());

        $this->actingAs($actor, 'sanctum')
            ->postJson('/api/admin/finance/expense-payments/'.$payment['id'].'/reverse', [
                'reason' => 'Again',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('payment');
    }

    public function test_idempotency_key_replays_one_payment_and_one_posting(): void
    {
        $actor = $this->admin();
        $partner = $this->partner('Partner One');
        $account = $this->account();
        $expense = $this->approvedExpense($partner, $actor, '250.00');

        $payload = [
            'amount' => '100.00',
            'account_id' => $account->id,
            'idempotency_key' => 'payment-key-1',
        ];

        $first = $this->postPayment($actor, $expense, $payload)->assertCreated();
        $second = $this->postPayment($actor, $expense, $payload)->assertOk();

        $this->assertSame($first->json('data.id'), $second->json('data.id'));
        $this->assertTrue($second->json('replayed'));
        $this->assertSame(1, ExpensePayment::query()->count());
        $this->assertSame(1, FinanceTransaction::query()
            ->where('category', FinanceTransaction::CATEGORY_PARTNER_EXPENSE_SETTLEMENT)
            ->count());
    }

    public function test_idempotency_key_is_generated_when_not_supplied_and_replays_same_request(): void
    {
        $actor = $this->admin();
        $partner = $this->partner('Partner One');
        $account = $this->account();
        $expense = $this->approvedExpense($partner, $actor, '250.00');

        $payload = [
            'amount' => '100.00',
            'account_id' => $account->id,
            'transaction_reference' => 'AUTO-IDEMPOTENCY-1',
        ];

        $first = $this->postPayment($actor, $expense, $payload)->assertCreated();
        $second = $this->postPayment($actor, $expense, $payload)->assertOk();

        $this->assertSame($first->json('data.id'), $second->json('data.id'));
        $this->assertTrue($second->json('replayed'));

        $payment = ExpensePayment::query()->findOrFail($first->json('data.id'));
        $this->assertNotNull($payment->idempotency_key);
        $this->assertStringStartsWith('epay-', $payment->idempotency_key);
        $this->assertLessThanOrEqual(150, strlen($payment->idempotency_key));
        $this->assertSame(1, ExpensePayment::query()->count());
        $this->assertSame(1, FinanceTransaction::query()
            ->where('category', FinanceTransaction::CATEGORY_PARTNER_EXPENSE_SETTLEMENT)
            ->count());
    }

    public function test_generated_idempotency_keys_are_distinct_for_different_payments(): void
    {
        $actor = $this->admin();
        $partner = $this->partner('Partner One');
        $account = $this->account();
        $expense = $this->approvedExpense($partner, $actor, '250.00');

        $this->postPayment($actor, $expense, [
            'amount' => '100.00',
            'account_id' => $account->id,
            'transaction_reference' => 'AUTO-KEY-1',
        ])->assertCreated();

        $this->postPayment($actor, $expense, [
            'amount' => '75.00',
            'account_id' => $account->id,
            'transaction_reference' => 'AUTO-KEY-2',
        ])->assertCreated();

        $keys = ExpensePayment::query()->orderBy('id')->pluck('idempotency_key')->all();

        $this->assertCount(2, $keys);
        $this->assertNotNull($keys[0]);
        $this->assertNotNull($keys[1]);
        $this->assertNotSame($keys[0], $keys[1]);
        $this->assertSame(2, FinanceTransaction::query()
            ->where('category', FinanceTransaction::CATEGORY_PARTNER_EXPENSE_SETTLEMENT)
            ->count());
    }

    public function test_conditional_payer_fields_are_stored_exclusively_and_expense_status_unchanged(): void
    {
        $actor = $this->admin();
        $partner = $this->partner('Partner One');
        $account = $this->account();
        $expense = $this->approvedExpense($partner, $actor, '250.00');

        $partnerPayment = $this->postPayment($actor, $expense, [
            'amount' => '50.00',
            'paid_by' => ExpensePayment::PAID_BY_PARTNER,
            'partner_id' => $partner->id,
            'transaction_reference' => 'CONDITIONAL-PARTNER',
        ])->assertCreated();

        $partnerRow = ExpensePayment::query()->findOrFail($partnerPayment->json('data.id'));
        $this->assertSame(ExpensePayment::PAID_BY_PARTNER, $partnerRow->paid_by);
        $this->assertSame($partner->id, (int) $partnerRow->partner_id);
        $this->assertNull($partnerRow->account_id);

        $businessActor = $this->admin();
        $businessExpense = $this->businessSubmittedExpense($businessActor, '250.00');
        $businessPayment = $this->postPayment($businessActor, $businessExpense, [
            'amount' => '50.00',
            'paid_by' => ExpensePayment::PAID_BY_BUSINESS,
            'partner_id' => null,
            'account_id' => $account->id,
            'transaction_reference' => 'CONDITIONAL-BUSINESS',
        ])->assertCreated();

        $businessRow = ExpensePayment::query()->findOrFail($businessPayment->json('data.id'));
        $this->assertSame(ExpensePayment::PAID_BY_BUSINESS, $businessRow->paid_by);
        $this->assertSame($account->id, (int) $businessRow->account_id);
        $this->assertNull($businessRow->partner_id);

        $this->assertSame('APPROVED', DB::table('expenses')->where('id', $expense->id)->value('status'));
        $this->assertSame(2, ExpensePayment::query()->count());
        $this->assertSame(2, FinanceTransaction::query()
            ->where('category', FinanceTransaction::CATEGORY_PARTNER_EXPENSE_SETTLEMENT)
            ->count());
    }

    public function test_pending_expense_cannot_receive_a_payment(): void
    {
        $actor = $this->admin();
        $partner = $this->partner('Partner One');
        $account = $this->account();
        $expense = $this->approvedExpense($partner, $actor, '250.00', [
            'status' => PartnerExpense::STATUS_PENDING,
        ]);

        $this->postPayment($actor, $expense, [
            'amount' => '50.00',
            'account_id' => $account->id,
        ])->assertUnprocessable()->assertJsonValidationErrors('expense');

        $this->assertSame(0, ExpensePayment::query()->count());
        $this->assertSame(0, FinanceTransaction::query()->count());
    }

    public function test_payment_history_is_scoped_to_the_requested_expense_and_newest_first(): void
    {
        $actor = $this->admin();
        $partner = $this->partner('Partner One');
        $account = $this->account();
        $expenseA = $this->approvedExpense($partner, $actor, '250.00');
        $expenseB = $this->approvedExpense($partner, $actor, '300.00');

        $this->postPayment($actor, $expenseA, [
            'amount' => '25.00',
            'account_id' => $account->id,
            'transaction_reference' => 'REF-A',
            'payment_date' => '2026-11-01',
        ])->assertCreated();

        $this->postPayment($actor, $expenseA, [
            'amount' => '50.00',
            'account_id' => $account->id,
            'transaction_reference' => 'REF-A-NEW',
            'payment_date' => '2026-11-20',
        ])->assertCreated();

        $this->postPayment($actor, $expenseB, [
            'amount' => '75.00',
            'account_id' => $account->id,
            'transaction_reference' => 'REF-B',
            'payment_date' => '2026-11-25',
        ])->assertCreated();

        $this->detail($actor, $expenseA)
            ->assertOk()
            ->assertJsonCount(2, 'data.payments')
            ->assertJsonPath('data.payments.0.transactionReference', 'REF-A-NEW')
            ->assertJsonPath('data.payments.1.transactionReference', 'REF-A');

        $this->detail($actor, $expenseB)
            ->assertOk()
            ->assertJsonCount(1, 'data.payments')
            ->assertJsonPath('data.payments.0.transactionReference', 'REF-B');
    }

    public function test_detail_includes_payment_progress_and_full_payment_history_fields(): void
    {
        $actor = $this->admin();
        $partner = $this->partner('Partner One');
        $account = $this->account();
        $expense = $this->approvedExpense($partner, $actor, '250.00');

        $this->postPayment($actor, $expense, [
            'amount' => '100.00',
            'paid_by' => ExpensePayment::PAID_BY_PARTNER,
            'partner_id' => $partner->id,
            'transaction_reference' => 'HISTORY-REF-1',
            'notes' => 'Paid at office',
        ])->assertCreated();

        $this->postPayment($actor, $expense, [
            'amount' => '25.00',
            'paid_by' => ExpensePayment::PAID_BY_PARTNER,
            'partner_id' => $partner->id,
            'transaction_reference' => 'HISTORY-REF-2',
        ])->assertCreated();

        $this->detail($actor, $expense)
            ->assertOk()
            ->assertJsonPath('data.approvalStatus', 'APPROVED')
            ->assertJsonPath('data.paymentProgress', 50)
            ->assertJsonPath('data.payments.0.paidBy', 'PARTNER')
            ->assertJsonPath('data.payments.0.accountName', null)
            ->assertJsonPath('data.payments.0.partnerName', 'Partner One')
            ->assertJsonPath('data.payments.0.transactionReference', 'HISTORY-REF-2')
            ->assertJsonPath('data.payments.1.paidBy', 'PARTNER')
            ->assertJsonPath('data.payments.1.partnerName', 'Partner One')
            ->assertJsonPath('data.payments.1.accountName', null)
            ->assertJsonPath('data.payments.1.transactionReference', 'HISTORY-REF-1')
            ->assertJsonPath('data.payments.1.notes', 'Paid at office');
    }

    public function test_filters_search_by_partner_type_status_date_and_text(): void
    {
        $actor = $this->admin();
        $otherActor = $this->admin();
        $partnerOne = $this->partner('Alpha Partner');
        $partnerTwo = $this->partner('Beta Partner');
        $account = $this->account();

        $target = $this->approvedExpense($partnerOne, $actor, '250.00', [
            'description' => 'Unique courier description',
        ]);
        $other = $this->approvedExpense($partnerTwo, $otherActor, '300.00', [
            'expense_type' => 'business',
            'description' => 'Other description',
        ]);

        $this->postPayment($otherActor, $other, [
            'amount' => '300.00',
            'paid_by' => ExpensePayment::PAID_BY_PARTNER,
            'partner_id' => $partnerTwo->id,
        ])->assertCreated();

        $response = $this->actingAs($actor, 'sanctum')
            ->getJson('/api/admin/finance/expense-payments?'
                .http_build_query([
                    'partner_id' => $partnerOne->id,
                    'expense_type' => 'PARTNER',
                    'payment_status' => 'UNPAID',
                    'from' => '2026-11-01',
                    'to' => '2026-11-30',
                    'search' => 'Unique courier',
                ]))
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.id', $target->id)
            ->assertJsonPath('data.0.paymentStatus', 'UNPAID')
            ->assertJsonPath('summary.totalApprovedExpenses', 1);
    }

    public function test_identical_new_payments_with_distinct_submission_tokens_are_both_recorded(): void
    {
        $actor = $this->admin();
        $account = $this->account();
        $expense = $this->businessSubmittedExpense($actor, '250.00');

        $payload = [
            'amount' => '50.00',
            'paid_by' => ExpensePayment::PAID_BY_BUSINESS,
            'account_id' => $account->id,
            'transaction_reference' => 'SAME-REF',
            'payment_date' => '2026-11-28',
            'notes' => 'Same visible details',
        ];

        $first = $this->postPayment($actor, $expense, $payload + ['submission_token' => 'form-1'])
            ->assertCreated()
            ->assertJsonPath('replayed', false);

        $second = $this->postPayment($actor, $expense, $payload + ['submission_token' => 'form-2'])
            ->assertCreated()
            ->assertJsonPath('replayed', false);

        $this->assertNotSame($first->json('data.id'), $second->json('data.id'));
        $this->assertSame(2, ExpensePayment::query()->count());
        $this->assertSame(2, FinanceTransaction::query()
            ->where('category', FinanceTransaction::CATEGORY_PARTNER_EXPENSE_SETTLEMENT)
            ->count());
    }

    public function test_same_submission_token_replays_an_identical_payment(): void
    {
        $actor = $this->admin();
        $account = $this->account();
        $expense = $this->businessSubmittedExpense($actor, '250.00');

        $payload = [
            'amount' => '50.00',
            'paid_by' => ExpensePayment::PAID_BY_BUSINESS,
            'account_id' => $account->id,
            'transaction_reference' => 'RETRY-REF',
            'payment_date' => '2026-11-28',
            'notes' => 'Retry test',
            'submission_token' => 'form-1',
        ];

        $first = $this->postPayment($actor, $expense, $payload)->assertCreated();
        $retry = $this->postPayment($actor, $expense, $payload)
            ->assertOk()
            ->assertJsonPath('replayed', true);

        $this->assertSame($first->json('data.id'), $retry->json('data.id'));
        $this->assertSame(1, ExpensePayment::query()->count());
        $this->assertSame(1, FinanceTransaction::query()
            ->where('category', FinanceTransaction::CATEGORY_PARTNER_EXPENSE_SETTLEMENT)
            ->count());
    }

    public function test_only_the_submitting_partner_is_exposed_and_accepted(): void
    {
        $actor = $this->admin();
        $submitter = $this->partner('Mantripragada Sushma');
        $otherPartner = $this->partner('Naru Sunita');
        $account = $this->account();
        $expense = $this->approvedExpense($submitter, $actor, '250.00');

        $this->detail($actor, $expense)
            ->assertOk()
            ->assertJsonPath('data.submitterPartnerId', $submitter->id)
            ->assertJsonPath('data.submitterPartnerName', 'Mantripragada Sushma');

        $this->postPayment($actor, $expense, [
            'amount' => '50.00',
            'paid_by' => ExpensePayment::PAID_BY_PARTNER,
            'partner_id' => $otherPartner->id,
            'account_id' => $account->id,
            'submission_token' => 'other-partner',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('partner_id');

        $this->postPayment($actor, $expense, [
            'amount' => '100.00',
            'paid_by' => ExpensePayment::PAID_BY_PARTNER,
            'partner_id' => $submitter->id,
            'account_id' => $account->id,
            'submission_token' => 'submitting-partner',
        ])->assertCreated()
            ->assertJsonPath('data.partnerId', $submitter->id)
            ->assertJsonPath('data.partnerName', 'Mantripragada Sushma');

        $this->assertSame($submitter->id, (int) ExpensePayment::query()->value('partner_id'));
        $this->assertSame(0, ExpensePayment::query()->where('partner_id', $otherPartner->id)->count());
    }

    public function test_each_expense_resolves_its_own_submitting_partner_from_created_by(): void
    {
        $sushmaActor = $this->admin();
        $sunitaActor = $this->admin();
        $sushma = $this->partner('Mantripragada Sushma');
        $sunita = $this->partner('Naru Sunita');

        $sushmaExpense = $this->approvedExpense($sushma, $sushmaActor, '250.00');
        $sunitaExpense = $this->approvedExpense($sunita, $sunitaActor, '300.00');

        $this->detail($sushmaActor, $sushmaExpense)
            ->assertOk()
            ->assertJsonPath('data.submitterPartnerId', $sushma->id)
            ->assertJsonPath('data.submitterPartnerName', 'Mantripragada Sushma');

        $this->detail($sunitaActor, $sunitaExpense)
            ->assertOk()
            ->assertJsonPath('data.submitterPartnerId', $sunita->id)
            ->assertJsonPath('data.submitterPartnerName', 'Naru Sunita');

        $this->postPayment($sunitaActor, $sushmaExpense, [
            'amount' => '50.00',
            'paid_by' => ExpensePayment::PAID_BY_PARTNER,
            'partner_id' => $sunita->id,
            'submission_token' => 'wrong-partner',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('partner_id');

        $this->postPayment($sushmaActor, $sunitaExpense, [
            'amount' => '50.00',
            'paid_by' => ExpensePayment::PAID_BY_PARTNER,
            'partner_id' => $sushma->id,
            'submission_token' => 'still-wrong-partner',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('partner_id');
    }

    public function test_business_submitted_expense_keeps_business_payment_and_rejects_partner_payment(): void
    {
        $actor = $this->admin();
        $account = $this->account();
        $expense = $this->businessSubmittedExpense($actor, '250.00');

        $this->detail($actor, $expense)
            ->assertOk()
            ->assertJsonPath('data.submitterPartnerId', null)
            ->assertJsonPath('data.submitterPartnerName', null)
            ->assertJsonPath('data.isPartnerSubmitted', false);

        $rejected = $this->postPayment($actor, $expense, [
            'amount' => '50.00',
            'paid_by' => ExpensePayment::PAID_BY_PARTNER,
            'partner_id' => $expense->partner_id,
            'submission_token' => 'partner-on-business-expense',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('paid_by');

        $this->assertStringContainsString(
            'not submitted by a partner',
            $rejected->json('errors.paid_by.0')
        );

        $this->postPayment($actor, $expense, [
            'amount' => '50.00',
            'paid_by' => ExpensePayment::PAID_BY_BUSINESS,
            'account_id' => $account->id,
            'submission_token' => 'business-on-business-expense',
        ])->assertCreated()
            ->assertJsonPath('data.paidBy', 'BUSINESS')
            ->assertJsonPath('data.partnerId', null)
            ->assertJsonPath('data.accountId', $account->id);

        $this->assertSame(1, ExpensePayment::query()->count());
    }

    public function test_partner_submitted_expense_rejects_business_payment(): void
    {
        $actor = $this->admin();
        $partner = $this->partner('Mantripragada Sushma');
        $account = $this->account();
        $expense = $this->approvedExpense($partner, $actor, '250.00');

        $this->detail($actor, $expense)
            ->assertOk()
            ->assertJsonPath('data.isPartnerSubmitted', true);

        $response = $this->postPayment($actor, $expense, [
            'amount' => '50.00',
            'paid_by' => ExpensePayment::PAID_BY_BUSINESS,
            'partner_id' => null,
            'account_id' => $account->id,
            'submission_token' => 'business-on-partner-expense',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('paid_by');

        $this->assertStringContainsString(
            'can only be paid by its submitting partner',
            $response->json('errors.paid_by.0')
        );
        $this->assertSame(0, ExpensePayment::query()->count());
    }

    public function test_partner_name_always_comes_from_expenses_partner_id_not_the_logged_in_user(): void
    {
        $partnerOneUser = $this->admin();
        $partnerTwoUser = $this->admin();
        $financeManager = $this->admin();

        $partnerOne = $this->partner('Partner One');
        $partnerTwo = $this->partner('Partner Two');
        $partnerOne->update(['user_id' => $partnerOneUser->id]);
        $partnerTwo->update(['user_id' => $partnerTwoUser->id]);

        // The expense belongs to Partner One, but its recorder resolves to
        // Partner Two. Partner identity must still come from expenses.partner_id.
        $expense = $this->approvedExpense($partnerOne, $partnerTwoUser, '250.00', [], false);

        foreach ([$partnerOneUser, $partnerTwoUser, $financeManager] as $actor) {
            $this->detail($actor, $expense)
                ->assertOk()
                ->assertJsonPath('data.partnerId', $partnerOne->id)
                ->assertJsonPath('data.partnerName', 'Partner One')
                // The recorder is still exposed separately, proving the two
                // concepts are not confused.
                ->assertJsonPath('data.submitterPartnerId', $partnerTwo->id)
                ->assertJsonPath('data.submitterPartnerName', 'Partner Two');
        }

        $this->actingAs($financeManager, 'sanctum')
            ->getJson('/api/admin/finance/expense-payments')
            ->assertOk()
            ->assertJsonPath('data.0.partnerId', $partnerOne->id)
            ->assertJsonPath('data.0.partnerName', 'Partner One');
    }

    public function test_partner_payment_stores_original_expense_partner_even_when_recorder_differs(): void
    {
        $partnerOneUser = $this->admin();
        $partnerTwoUser = $this->admin();
        $account = $this->account();

        $partnerOne = $this->partner('Partner One');
        $partnerTwo = $this->partner('Partner Two');
        $partnerOne->update(['user_id' => $partnerOneUser->id]);
        $partnerTwo->update(['user_id' => $partnerTwoUser->id]);

        $expense = $this->approvedExpense($partnerOne, $partnerTwoUser, '250.00', [], false);

        // The recorder's partner is not the original expense partner and is
        // therefore rejected.
        $this->postPayment($partnerTwoUser, $expense, [
            'amount' => '50.00',
            'paid_by' => ExpensePayment::PAID_BY_PARTNER,
            'partner_id' => $partnerTwo->id,
            'account_id' => $account->id,
            'submission_token' => 'wrong-original-partner',
        ])->assertUnprocessable()->assertJsonValidationErrors('partner_id');

        $this->postPayment($partnerTwoUser, $expense, [
            'amount' => '50.00',
            'paid_by' => ExpensePayment::PAID_BY_PARTNER,
            'partner_id' => $partnerOne->id,
            'account_id' => $account->id,
            'submission_token' => 'original-partner',
        ])->assertCreated()
            ->assertJsonPath('data.paidBy', ExpensePayment::PAID_BY_PARTNER)
            ->assertJsonPath('data.partnerId', $partnerOne->id)
            ->assertJsonPath('data.partnerName', 'Partner One');

        $this->assertSame($partnerOne->id, (int) ExpensePayment::query()->value('partner_id'));
    }

    public function test_business_payment_stores_null_partner_even_when_a_partner_is_submitted(): void
    {
        $actor = $this->admin();
        $account = $this->account();
        $expense = $this->businessSubmittedExpense($actor, '250.00');

        $this->postPayment($actor, $expense, [
            'amount' => '50.00',
            'paid_by' => ExpensePayment::PAID_BY_BUSINESS,
            'partner_id' => $expense->partner_id,
            'account_id' => $account->id,
            'submission_token' => 'business-null-partner',
        ])->assertCreated()
            ->assertJsonPath('data.paidBy', ExpensePayment::PAID_BY_BUSINESS)
            ->assertJsonPath('data.partnerId', null)
            ->assertJsonPath('data.partnerName', null);

        $row = ExpensePayment::query()->firstOrFail();
        $this->assertNull($row->partner_id);
        $this->assertSame($account->id, (int) $row->account_id);
    }

    public function test_payment_recorder_created_by_is_the_authenticated_user(): void
    {
        $recorder = $this->admin();
        $other = $this->admin();
        $partner = $this->partner('Partner One');
        $account = $this->account();
        $expense = $this->approvedExpense($partner, $recorder, '250.00');

        $payment = $this->postPayment($recorder, $expense, [
            'amount' => '50.00',
            'account_id' => $account->id,
            // A tampered client value must never override the session user.
            'created_by' => $other->id,
        ])->assertCreated()->json('data');

        $row = ExpensePayment::query()->findOrFail($payment['id']);
        $this->assertSame($recorder->id, (int) $row->created_by);
        $this->assertNotSame($other->id, (int) $row->created_by);
    }
}
