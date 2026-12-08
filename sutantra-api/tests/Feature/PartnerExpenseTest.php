<?php

namespace Tests\Feature;

use App\Models\ExpenseCategory;
use App\Models\FinanceAccount;
use App\Models\FinanceAuditLog;
use App\Models\FinanceTransaction;
use App\Models\Partner;
use App\Models\PartnerExpense;
use App\Models\PartnerExpenseSettlement;
use App\Models\User;
use App\Services\Finance\FinanceLedgerService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Partner expenses use an accrual-lite workflow with strict two-partner,
 * authenticated in-app approval:
 *
 * - submission has no financial effect and is always attributed to the caller's
 *   own active partner profile;
 * - approval by the other active partner recognizes the operating expense and
 *   partner payable without cash movement;
 * - rejection records a reason and has no financial effect;
 * - WhatsApp only notifies and deep-links to the existing Finance screen;
 * - settlements are separate non-expense cash postings.
 */
class PartnerExpenseTest extends TestCase
{
    use RefreshDatabase;

    private int $partnerSequence = 0;

    protected function setUp(): void
    {
        parent::setUp();

        // Fake only the outbound WhatsApp call; no real message is ever sent.
        config()->set('services.whatsapp.service_url', 'https://example.test');
        config()->set('services.whatsapp.api_key', 'test-key');
        config()->set('services.whatsapp.phone_number_id', '1234567890');
        config()->set('app.frontend_url', 'https://app.example.test');

        Http::fake([
            '*' => Http::response(['messages' => [['id' => 'wamid-out-'.Str::uuid()]]], 200),
        ]);
    }

    private function superAdmin(): User
    {
        return User::factory()->create(['role' => User::ROLE_SUPER_ADMIN]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function admin(string $name = 'Admin', array $attributes = []): User
    {
        return User::factory()->create(array_merge([
            'role' => User::ROLE_ADMIN,
            'name' => $name,
        ], $attributes));
    }

    private function customer(): User
    {
        return User::factory()->create(['role' => User::ROLE_USER]);
    }

    /**
     * @return array{0: Partner, 1: User}
     */
    /**
     * Representative production shape: the partner already exists with its own
     * phone and may have no user_id link at all. Login identity is resolved by
     * matching the registered user phone to partners.phone.
     *
     * @return array{0: Partner, 1: User}
     */
    private function partnerUser(string $name, ?string $phone = null): array
    {
        $this->partnerSequence++;
        $phone ??= '9'.str_pad((string) (80000000 + $this->partnerSequence), 9, '0', STR_PAD_LEFT);
        $user = $this->admin($name.' User', ['phone' => $phone]);
        $partner = Partner::create([
            'name' => $name,
            'partner_code' => 'PTN-'.str_pad((string) $this->partnerSequence, 6, '0', STR_PAD_LEFT),
            'user_id' => null,
            'phone' => $phone,
            'status' => Partner::STATUS_ACTIVE,
        ]);

        return [$partner, $user];
    }

    private function account(): FinanceAccount
    {
        return FinanceAccount::create([
            'name' => 'Main Bank',
            'type' => FinanceAccount::TYPE_BANK,
            'opening_balance' => '1000.00',
            'currency' => 'INR',
            'is_active' => true,
        ]);
    }

    /**
     * The submitter is derived from the authenticated session, so the payload
     * deliberately contains no partner_id.
     *
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function payload(array $overrides = []): array
    {
        return array_merge([
            'expense_category' => 'Business Travel',
            'payment_mode' => 'UPI',
            'amount' => '250.00',
            'expense_date' => '2026-11-10',
            'description' => 'Courier charges paid by partner',
        ], $overrides);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function submit(User $actor, array $overrides = []): PartnerExpense
    {
        $response = $this->actingAs($actor, 'sanctum')
            ->postJson('/api/admin/finance/partner-expenses', $this->payload($overrides))
            ->assertCreated();

        return PartnerExpense::query()->findOrFail($response->json('data.id'));
    }

    private function approve(User $actor, PartnerExpense $expense, ?string $comment = null): TestResponse
    {
        return $this->actingAs($actor, 'sanctum')->postJson(
            "/api/admin/finance/partner-expenses/{$expense->id}/approve",
            $comment !== null ? ['comment' => $comment] : []
        );
    }

    private function reject(User $actor, PartnerExpense $expense, string $reason): TestResponse
    {
        return $this->actingAs($actor, 'sanctum')->postJson(
            "/api/admin/finance/partner-expenses/{$expense->id}/reject",
            ['reason' => $reason]
        );
    }

    /**
     * Read the outbound WhatsApp notification and extract the in-app deep link.
     * No approval credential is ever sent through WhatsApp.
     *
     * @return array{to: string, body: string, template: string, parameters: array<int, string>, url: string}
     */
    private function sentApprovalMessage(PartnerExpense $expense): array
    {
        $expectedUrl = 'https://app.example.test/admin/finance?tab=expenses&expense_id='.$expense->id;

        foreach (Http::recorded() as [$request, $response]) {
            $data = $request->data();
            $parameters = array_map(
                static fn ($parameter): string => (string) ($parameter['text'] ?? ''),
                $data['template']['components'][0]['parameters'] ?? []
            );
            $body = implode("\n", $parameters);

            if (! str_contains($body, 'Expense ID: '.$expense->id)) {
                continue;
            }
            if (! str_contains($body, $expectedUrl)) {
                $this->fail('Approval deep link was not included in the WhatsApp template parameters.');
            }

            return [
                'to' => (string) ($data['to'] ?? ''),
                'body' => $body,
                'template' => (string) ($data['template']['name'] ?? ''),
                'parameters' => $parameters,
                'url' => $expectedUrl,
            ];
        }

        $this->fail('No WhatsApp approval notification was sent for this expense.');
    }

    public function test_submission_approval_and_settlement_keep_expense_and_cash_separate(): void
    {
        [$partner, $submitter] = $this->partnerUser('Partner One');
        [, $approver] = $this->partnerUser('Partner Two');
        $account = $this->account();

        $created = $this->actingAs($submitter, 'sanctum')
            ->postJson('/api/admin/finance/partner-expenses', $this->payload())
            ->assertCreated()
            ->assertJsonPath('data.status', PartnerExpense::STATUS_PENDING)
            ->assertJsonPath('data.amount', '250.00')
            ->assertJsonPath('data.settledAmount', '0.00')
            ->assertJsonPath('data.outstandingAmount', '250.00')
            ->assertJsonPath('data.expenseCategory', 'Business Travel')
            ->assertJsonPath('data.paymentMode', 'UPI')
            ->assertJsonPath('data.expenseDate', '2026-11-10')
            ->assertJsonPath('data.partnerName', 'Partner One')
            ->assertJsonPath('data.partnerId', $partner->id)
            ->assertJsonPath('data.canApproveOrReject', false);

        $expenseId = $created->json('data.id');
        $this->assertSame(0, FinanceTransaction::query()->count());

        // The submitting partner cannot approve their own expense.
        $this->approve($submitter, PartnerExpense::findOrFail($expenseId))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('approval');

        // The other active partner decides inside the authenticated app.
        $this->approve($approver, PartnerExpense::findOrFail($expenseId))
            ->assertOk()
            ->assertJsonPath('data.status', PartnerExpense::STATUS_APPROVED);
        $this->assertSame(
            PartnerExpense::STATUS_APPROVED,
            PartnerExpense::query()->findOrFail($expenseId)->status
        );

        // Approval posts one balanced journal pair into the existing ledger:
        // debit Courier expense, credit the submitting partner's payable.
        $this->assertSame(2, FinanceTransaction::query()->count());
        $this->assertDatabaseHas('finance_transactions', [
            'reference_type' => PartnerExpense::class,
            'reference_id' => $expenseId,
            'journal_role' => 'DEBIT',
            'category' => FinanceTransaction::CATEGORY_PARTNER_EXPENSE_ACCRUAL,
            'ledger_account' => 'Operating Expenses - BUSINESS TRAVEL',
            'counter_account' => 'Partner Payable - Partner One',
            'direction' => FinanceTransaction::DIRECTION_DEBIT,
            'amount' => '250.00',
            'is_cash_effect' => 0,
            'is_journal' => 1,
        ]);
        $this->assertDatabaseHas('finance_transactions', [
            'reference_type' => PartnerExpense::class,
            'reference_id' => $expenseId,
            'journal_role' => 'CREDIT',
            'category' => FinanceTransaction::CATEGORY_PARTNER_EXPENSE_PAYABLE,
            'ledger_account' => 'Partner Payable - Partner One',
            'counter_account' => 'Operating Expenses - BUSINESS TRAVEL',
            'direction' => FinanceTransaction::DIRECTION_CREDIT,
            'amount' => '250.00',
            'is_cash_effect' => 0,
            'is_journal' => 1,
        ]);
        $this->assertSame(
            PartnerExpense::POSTING_POSTED,
            PartnerExpense::query()->findOrFail($expenseId)->posting_status
        );

        // The report shows one logical expense, not both balanced journal legs,
        // and no ledger/summary dashboard fields.
        $ledgerResponse = $this->actingAs($approver, 'sanctum')
            ->getJson('/api/admin/finance/transactions?per_page=100')
            ->assertOk();
        $this->assertSame(1, $ledgerResponse->json('meta.total'));
        $this->assertSame('EXPENSE', $ledgerResponse->json('data.0.type'));
        $this->assertSame('Partner One', $ledgerResponse->json('data.0.partner'));
        $this->assertSame('250.00', $ledgerResponse->json('data.0.amount'));
        $this->assertSame(1, $ledgerResponse->json('data.0.sign'));
        $this->assertStringContainsString('Partner expense #'.$expenseId, (string) $ledgerResponse->json('data.0.transaction'));
        $this->assertNull($ledgerResponse->json('meta.summary'));

        $journalId = FinanceTransaction::query()->where('journal_role', 'DEBIT')->value('id');
        $detail = $this->actingAs($approver, 'sanctum')
            ->getJson("/api/admin/finance/transactions/{$journalId}")
            ->assertOk();
        $this->assertCount(2, $detail->json('data.journalEntries'));
        $this->assertSame('250.00', $detail->json('data.balances.debit'));
        $this->assertSame('250.00', $detail->json('data.balances.credit'));

        $pnl = $this->actingAs($approver, 'sanctum')
            ->getJson('/api/admin/finance/reports/pnl?from=2026-11-01&to=2026-11-30')
            ->assertOk();

        $line = collect($pnl->json('lines'))
            ->firstWhere('lineItem', 'Partner-paid expenses (recognized)');
        $this->assertNotNull($line);
        $this->assertSame('250.00', $line['amount']);
        $this->assertSame('250.00', $pnl->json('summary.operatingExpenses'));
        $this->assertSame('250.00', $pnl->json('summary.outstandingPartnerExpensePayable'));

        $settled = $this->actingAs($this->superAdmin(), 'sanctum')
            ->postJson("/api/admin/finance/partner-expenses/{$expenseId}/settle", [
                'account_id' => $account->id,
                'amount' => '250.00',
                'settlement_date' => '2026-11-18',
            ])
            ->assertCreated()
            ->assertJsonPath('data.status', PartnerExpense::STATUS_SETTLED)
            ->assertJsonPath('data.settledAmount', '250.00')
            ->assertJsonPath('data.outstandingAmount', '0.00')
            ->assertJsonPath('settlement.amount', '250.00');

        $this->assertSame(3, FinanceTransaction::query()->count());
        $this->assertDatabaseHas('finance_transactions', [
            'category' => FinanceTransaction::CATEGORY_PARTNER_EXPENSE_SETTLEMENT,
            'direction' => FinanceTransaction::DIRECTION_CREDIT,
            'amount' => '250.00',
            'transaction_date' => '2026-11-18',
            'partner_id' => $partner->id,
            'account_id' => $account->id,
            'reference_type' => PartnerExpenseSettlement::class,
            'reference_id' => $settled->json('settlement.id'),
        ]);

        $afterSettlementLedger = $this->actingAs($approver, 'sanctum')
            ->getJson('/api/admin/finance/transactions?per_page=100')
            ->assertOk();
        $this->assertSame(2, $afterSettlementLedger->json('meta.total'));
        $this->assertSame(
            ['EXPENSE', 'PAYMENT'],
            collect($afterSettlementLedger->json('data'))->pluck('type')->sort()->values()->all()
        );
        $paymentRow = collect($afterSettlementLedger->json('data'))->firstWhere('type', 'PAYMENT');
        $this->assertSame('Partner One', $paymentRow['partner']);
        $this->assertSame('250.00', $paymentRow['amount']);
        $this->assertSame(-1, $paymentRow['sign']);
        $this->assertSame(
            75000,
            app(FinanceLedgerService::class)->accountBalanceMinor($account->refresh())
        );

        $afterSettlement = $this->actingAs($approver, 'sanctum')
            ->getJson('/api/admin/finance/reports/pnl?from=2026-11-01&to=2026-11-30')
            ->assertOk();

        // Settlement moves cash but must not create a second business expense.
        $this->assertSame('250.00', $afterSettlement->json('summary.operatingExpenses'));
        $this->assertSame('0.00', $afterSettlement->json('summary.outstandingPartnerExpensePayable'));
        $settlementLine = collect($afterSettlement->json('lines'))
            ->firstWhere('lineItem', 'Partner expense settlements paid (not an expense)');
        $this->assertSame('250.00', $settlementLine['amount']);

        foreach (['PARTNER_EXPENSE_SUBMITTED', 'PARTNER_EXPENSE_APPROVED', 'PARTNER_EXPENSE_SETTLED'] as $action) {
            $this->assertDatabaseHas('finance_audit_logs', [
                'action' => $action,
                'entity_type' => 'partner_expense',
                'entity_id' => $expenseId,
            ]);
        }
    }

    public function test_partner_ledger_excludes_non_posted_rows_and_pending_expenses(): void
    {
        [$partner, $submitter] = $this->partnerUser('Partner One');
        [, $approver] = $this->partnerUser('Partner Two');
        $account = $this->account();

        // A non-posted row and an unapproved expense must never reach the report.
        FinanceTransaction::query()->create([
            'transaction_number' => 'TXN-NON-POSTED',
            'account_id' => $account->id,
            'partner_id' => $partner->id,
            'category' => FinanceTransaction::CATEGORY_ADJUSTMENT,
            'direction' => FinanceTransaction::DIRECTION_CREDIT,
            'amount' => '999.00',
            'transaction_date' => '2026-11-10',
            'description' => 'Reversed entry hidden from ledger',
            'status' => FinanceTransaction::STATUS_REVERSED,
        ]);
        $this->submit($submitter);

        $response = $this->actingAs($approver, 'sanctum')
            ->getJson('/api/admin/finance/transactions?per_page=100')
            ->assertOk();

        $this->assertSame(0, $response->json('meta.total'));
        $this->assertNull($response->json('meta.summary'));
    }

    public function test_partner_ledger_filters_and_pagination_work_together(): void
    {
        [$firstPartner, $submitter] = $this->partnerUser('Partner One');
        [$secondPartner, $approver] = $this->partnerUser('Partner Two');
        $account = $this->account();

        $firstExpense = $this->submit($submitter, [
            'amount' => '120.00',
            'description' => 'First partner expense',
            'expense_date' => '2026-11-05',
        ]);
        $this->approve($approver, $firstExpense)->assertOk();

        $secondExpense = $this->submit($approver, [
            'amount' => '80.00',
            'description' => 'Second partner expense',
            'expense_date' => '2026-11-12',
        ]);
        $this->approve($submitter, $secondExpense)->assertOk();

        $this->actingAs($this->superAdmin(), 'sanctum')
            ->postJson("/api/admin/finance/partner-expenses/{$firstExpense->id}/settle", [
                'account_id' => $account->id,
                'amount' => '120.00',
                'settlement_date' => '2026-11-15',
            ])
            ->assertCreated();

        $all = $this->actingAs($approver, 'sanctum')
            ->getJson('/api/admin/finance/transactions?per_page=1&page=1')
            ->assertOk();
        $this->assertSame(3, $all->json('meta.total'));
        $this->assertSame(3, $all->json('meta.lastPage'));
        $this->assertCount(1, $all->json('data'));

        $firstPartnerRows = $this->actingAs($approver, 'sanctum')
            ->getJson('/api/admin/finance/transactions?partner_id='.$firstPartner->id)
            ->assertOk();
        $this->assertSame(2, $firstPartnerRows->json('meta.total'));
        $this->assertSame(
            ['Partner One', 'Partner One'],
            collect($firstPartnerRows->json('data'))->pluck('partner')->all()
        );

        $secondPartnerRows = $this->actingAs($approver, 'sanctum')
            ->getJson('/api/admin/finance/transactions?partner_id='.$secondPartner->id)
            ->assertOk();
        $this->assertSame(1, $secondPartnerRows->json('meta.total'));
        $this->assertSame('EXPENSE', $secondPartnerRows->json('data.0.type'));

        $payments = $this->actingAs($approver, 'sanctum')
            ->getJson('/api/admin/finance/transactions?type=PAYMENT')
            ->assertOk();
        $this->assertSame(1, $payments->json('meta.total'));
        $this->assertSame('Partner One', $payments->json('data.0.partner'));

        $dated = $this->actingAs($approver, 'sanctum')
            ->getJson('/api/admin/finance/transactions?from=2026-11-10&to=2026-11-15')
            ->assertOk();
        $this->assertSame(2, $dated->json('meta.total'));
    }

    public function test_partial_settlements_and_reversal_restore_the_payable(): void
    {
        [$partner, $submitter] = $this->partnerUser('Partner One');
        [, $approver] = $this->partnerUser('Partner Two');
        $account = $this->account();
        $admin = $this->admin('Finance Admin');

        $expense = $this->submit($submitter);
        $this->approve($approver, $expense)->assertOk();

        // Settlement is impossible before approval.
        $unapproved = $this->submit($submitter);
        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/admin/finance/partner-expenses/{$unapproved->id}/settle", [
                'account_id' => $account->id,
                'amount' => '10.00',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('expense');

        $first = $this->actingAs($admin, 'sanctum')
            ->postJson("/api/admin/finance/partner-expenses/{$expense->id}/settle", [
                'account_id' => $account->id,
                'amount' => '100.00',
                'settlement_date' => '2026-11-18',
            ])
            ->assertCreated()
            ->assertJsonPath('data.status', PartnerExpense::STATUS_PARTIALLY_SETTLED)
            ->assertJsonPath('data.settledAmount', '100.00')
            ->assertJsonPath('data.outstandingAmount', '150.00');

        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/admin/finance/partner-expenses/{$expense->id}/settle", [
                'account_id' => $account->id,
                'amount' => '200.00',
                'settlement_date' => '2026-11-18',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('amount');

        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/admin/finance/partner-expenses/{$expense->id}/settle", [
                'account_id' => $account->id,
                'amount' => '150.00',
                'settlement_date' => '2026-11-19',
            ])
            ->assertCreated()
            ->assertJsonPath('data.status', PartnerExpense::STATUS_SETTLED)
            ->assertJsonPath('data.outstandingAmount', '0.00');

        // Two journal legs plus the two settlement cash rows.
        $this->assertSame(4, FinanceTransaction::query()->count());
        $this->assertSame(
            75000,
            app(FinanceLedgerService::class)->accountBalanceMinor($account->refresh())
        );

        $firstSettlementId = $first->json('settlement.id');

        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/admin/finance/partner-expense-settlements/{$firstSettlementId}/reverse", [
                'reason' => 'Paid from the wrong account',
            ])
            ->assertOk()
            ->assertJsonPath('data.status', PartnerExpense::STATUS_PARTIALLY_SETTLED)
            ->assertJsonPath('data.settledAmount', '150.00')
            ->assertJsonPath('data.outstandingAmount', '100.00');

        $this->assertSame(5, FinanceTransaction::query()->count());
        $this->assertDatabaseHas('finance_transactions', [
            'category' => FinanceTransaction::CATEGORY_REVERSAL,
            'direction' => FinanceTransaction::DIRECTION_DEBIT,
            'amount' => '100.00',
        ]);
        $this->assertSame(
            85000,
            app(FinanceLedgerService::class)->accountBalanceMinor($account->refresh())
        );

        // A settlement can only be reversed once.
        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/admin/finance/partner-expense-settlements/{$firstSettlementId}/reverse", [
                'reason' => 'Paid from the wrong account',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('settlement');
        $this->assertSame(5, FinanceTransaction::query()->count());

        $this->assertDatabaseHas('finance_audit_logs', [
            'action' => 'PARTNER_EXPENSE_SETTLEMENT_REVERSED',
            'entity_type' => 'partner_expense',
            'entity_id' => $expense->id,
        ]);
    }

    public function test_rejection_and_cancellation_have_no_financial_effect(): void
    {
        [$partner, $submitter] = $this->partnerUser('Partner One');
        [, $reviewer] = $this->partnerUser('Partner Two');
        $account = $this->account();

        $rejected = $this->submit($submitter);

        $this->reject($submitter, $rejected, 'Not a business expense')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('approval');

        $this->reject($reviewer, $rejected, 'Not a business expense')
            ->assertOk()
            ->assertJsonPath('data.status', PartnerExpense::STATUS_REJECTED);
        $rejected->refresh();
        $this->assertSame(PartnerExpense::STATUS_REJECTED, $rejected->status);
        $rejectAction = $rejected->actions()->where('action', 'REJECTED')->firstOrFail();
        $this->assertSame('Not a business expense', $rejectAction->reason);

        $this->assertSame(0, FinanceTransaction::query()->count());

        $pnl = $this->actingAs($reviewer, 'sanctum')
            ->getJson('/api/admin/finance/reports/pnl?from=2026-11-01&to=2026-11-30')
            ->assertOk();
        $this->assertSame('0.00', $pnl->json('summary.operatingExpenses'));

        // Once a decision is recorded, cancellation is no longer allowed.
        $this->actingAs($submitter, 'sanctum')
            ->postJson("/api/admin/finance/partner-expenses/{$rejected->id}/cancel")
            ->assertUnprocessable()
            ->assertJsonValidationErrors('expense');

        $cancelled = $this->submit($submitter);
        $this->actingAs($submitter, 'sanctum')
            ->postJson("/api/admin/finance/partner-expenses/{$cancelled->id}/cancel", [
                'reason' => 'Entered twice',
            ])
            ->assertOk()
            ->assertJsonPath('data.status', PartnerExpense::STATUS_CANCELLED);

        $settled = $this->submit($submitter);
        $this->approve($reviewer, $settled)->assertOk();
        $this->actingAs($this->superAdmin(), 'sanctum')
            ->postJson("/api/admin/finance/partner-expenses/{$settled->id}/settle", [
                'account_id' => $account->id,
                'amount' => '250.00',
                'settlement_date' => '2026-11-18',
            ])
            ->assertCreated();

        $this->actingAs($submitter, 'sanctum')
            ->postJson("/api/admin/finance/partner-expenses/{$settled->id}/cancel")
            ->assertUnprocessable()
            ->assertJsonValidationErrors('expense');

        // One approved expense = two journal legs + one settlement cash row.
        $this->assertSame(3, FinanceTransaction::query()->count());
        $this->assertSame(0, FinanceTransaction::query()->where('reference_id', $cancelled->id)
            ->where('reference_type', PartnerExpense::class)->count());
    }

    public function test_creation_validation_and_idempotency_are_enforced(): void
    {
        [, $firstAdmin] = $this->partnerUser('Partner One');
        [, $secondAdmin] = $this->partnerUser('Partner Two');

        $this->actingAs($firstAdmin, 'sanctum')
            ->postJson('/api/admin/finance/partner-expenses', [
                'amount' => '250.00',
                'expense_date' => '2026-11-10',
                'description' => 'Missing category and mode',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['expense_category', 'payment_mode']);

        $payload = $this->payload(['idempotency_key' => 'courier-2026-11-10']);

        $first = $this->actingAs($firstAdmin, 'sanctum')
            ->postJson('/api/admin/finance/partner-expenses', $payload)
            ->assertCreated()
            ->assertJsonPath('replayed', false);

        $this->actingAs($firstAdmin, 'sanctum')
            ->postJson('/api/admin/finance/partner-expenses', $payload)
            ->assertOk()
            ->assertJsonPath('replayed', true)
            ->assertJsonPath('data.id', $first->json('data.id'));

        // Idempotency keys are scoped to the actor.
        $this->actingAs($secondAdmin, 'sanctum')
            ->postJson('/api/admin/finance/partner-expenses', $payload)
            ->assertCreated()
            ->assertJsonPath('replayed', false);

        $this->assertSame(2, PartnerExpense::query()->count());
        $this->assertSame(0, FinanceTransaction::query()->count());
    }

    public function test_role_access_and_list_filters(): void
    {
        [, $submitter] = $this->partnerUser('Partner One');
        [, $approver] = $this->partnerUser('Partner Two');
        $customer = $this->customer();
        $account = $this->account();

        $this->actingAs($customer, 'sanctum')
            ->getJson('/api/admin/finance/partner-expenses')
            ->assertForbidden();

        $this->actingAs($customer, 'sanctum')
            ->postJson('/api/admin/finance/partner-expenses', $this->payload())
            ->assertForbidden();

        $expense = $this->submit($submitter);

        $this->actingAs($submitter, 'sanctum')
            ->getJson('/api/admin/finance/partner-expenses')
            ->assertOk()
            ->assertJsonPath('data.0.id', $expense->id)
            ->assertJsonPath('meta.total', 1);

        $this->actingAs($submitter, 'sanctum')
            ->getJson('/api/admin/finance/partner-expenses?status=PENDING')
            ->assertOk()
            ->assertJsonPath('meta.total', 1);

        $this->actingAs($submitter, 'sanctum')
            ->getJson('/api/admin/finance/partner-expenses?status=SETTLED')
            ->assertOk()
            ->assertJsonPath('meta.total', 0);

        $this->actingAs($submitter, 'sanctum')
            ->getJson("/api/admin/finance/partner-expenses/{$expense->id}")
            ->assertOk()
            ->assertJsonPath('data.id', $expense->id);

        // Settlements remain visible through the list/show payloads.
        $this->approve($approver, $expense)->assertOk();

        $this->actingAs($this->superAdmin(), 'sanctum')
            ->postJson("/api/admin/finance/partner-expenses/{$expense->id}/settle", [
                'account_id' => $account->id,
                'amount' => '100.00',
                'settlement_date' => '2026-11-18',
            ])
            ->assertCreated();

        $this->actingAs($submitter, 'sanctum')
            ->getJson("/api/admin/finance/partner-expenses/{$expense->id}")
            ->assertOk()
            ->assertJsonPath('data.settlements.0.amount', '100.00')
            ->assertJsonPath('data.outstandingAmount', '150.00');

        // Submission, approval, posting and settlement are distinct audit events.
        $this->assertSame(4, FinanceAuditLog::query()->where('entity_type', 'partner_expense')->count());
    }

    public function test_partner_expense_list_combines_filters_and_paginates(): void
    {
        [$firstPartner, $submitter] = $this->partnerUser('Partner One');
        [, $approver] = $this->partnerUser('Partner Two');

        $first = $this->submit($submitter, [
            'amount' => '100.00',
            'expense_date' => '2026-11-01',
            'description' => 'First matching expense',
        ]);
        $second = $this->submit($submitter, [
            'amount' => '200.00',
            'expense_date' => '2026-11-15',
            'description' => 'Second matching expense',
        ]);
        $this->submit($approver, [
            'amount' => '300.00',
            'expense_date' => '2026-11-10',
            'description' => 'Other partner expense',
        ]);

        // Unfiltered results include all three expenses.
        $this->actingAs($submitter, 'sanctum')
            ->getJson('/api/admin/finance/partner-expenses?per_page=2')
            ->assertOk()
            ->assertJsonPath('meta.total', 3)
            ->assertJsonCount(2, 'data');

        // Partner + status + date filters combine, and pagination is preserved
        // while the newest matching expense is returned first.
        $this->actingAs($submitter, 'sanctum')
            ->getJson('/api/admin/finance/partner-expenses?partner_id='.$firstPartner->id
                .'&status=PENDING&from=2026-11-01&to=2026-11-30&per_page=1')
            ->assertOk()
            ->assertJsonPath('meta.total', 2)
            ->assertJsonPath('meta.currentPage', 1)
            ->assertJsonPath('meta.lastPage', 2)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $second->id);

        $this->actingAs($submitter, 'sanctum')
            ->getJson('/api/admin/finance/partner-expenses?partner_id='.$firstPartner->id
                .'&status=PENDING&from=2026-11-01&to=2026-11-30&per_page=1&page=2')
            ->assertOk()
            ->assertJsonPath('meta.total', 2)
            ->assertJsonPath('data.0.id', $first->id);

        // A date range outside the data clears the filtered result.
        $this->actingAs($submitter, 'sanctum')
            ->getJson('/api/admin/finance/partner-expenses?partner_id='.$firstPartner->id
                .'&from=2026-12-01&to=2026-12-31')
            ->assertOk()
            ->assertJsonPath('meta.total', 0);
    }

    public function test_financial_overview_matches_approval_and_settlement_ledger(): void
    {
        [, $submitter] = $this->partnerUser('Partner One');
        [, $approver] = $this->partnerUser('Partner Two');
        $account = $this->account();
        $superAdmin = $this->superAdmin();

        $expense = $this->submit($submitter);

        $this->approve($approver, $expense)->assertOk();

        // Approval recognizes the expense and payable without moving cash.
        $this->actingAs($approver, 'sanctum')
            ->getJson('/api/admin/finance/overview')
            ->assertOk()
            ->assertJsonPath('data.summary.recordedOperatingExpenses', '250.00')
            ->assertJsonPath('data.summary.partnerExpenseSettlements', '0.00')
            ->assertJsonPath('data.summary.outstandingPartnerExpensePayables', '250.00')
            ->assertJsonPath('data.accountBalances.0.balance', '1000.00')
            ->assertJsonPath('data.partnerExpensePayables.0.partnerName', 'Partner One')
            ->assertJsonPath('data.partnerExpensePayables.0.recognizedExpenses', '250.00')
            ->assertJsonPath('data.partnerExpensePayables.0.settledAmount', '0.00')
            ->assertJsonPath('data.partnerExpensePayables.0.outstandingPayable', '250.00');

        // A partial settlement reduces cash and payable but never adds expense.
        $this->actingAs($superAdmin, 'sanctum')
            ->postJson("/api/admin/finance/partner-expenses/{$expense->id}/settle", [
                'account_id' => $account->id,
                'amount' => '100.00',
                'settlement_date' => '2026-11-18',
            ])
            ->assertCreated();

        $this->actingAs($approver, 'sanctum')
            ->getJson('/api/admin/finance/overview')
            ->assertOk()
            ->assertJsonPath('data.summary.recordedOperatingExpenses', '250.00')
            ->assertJsonPath('data.summary.partnerExpenseSettlements', '100.00')
            ->assertJsonPath('data.summary.outstandingPartnerExpensePayables', '150.00')
            ->assertJsonPath('data.accountBalances.0.balance', '900.00')
            ->assertJsonPath('data.partnerExpensePayables.0.settledAmount', '100.00')
            ->assertJsonPath('data.partnerExpensePayables.0.outstandingPayable', '150.00');

        // The final settlement leaves no payable and still only one expense.
        $this->actingAs($superAdmin, 'sanctum')
            ->postJson("/api/admin/finance/partner-expenses/{$expense->id}/settle", [
                'account_id' => $account->id,
                'amount' => '150.00',
                'settlement_date' => '2026-11-18',
            ])
            ->assertCreated();

        $this->actingAs($approver, 'sanctum')
            ->getJson('/api/admin/finance/overview')
            ->assertOk()
            ->assertJsonPath('data.summary.recordedOperatingExpenses', '250.00')
            ->assertJsonPath('data.summary.partnerExpenseSettlements', '250.00')
            ->assertJsonPath('data.summary.outstandingPartnerExpensePayables', '0.00')
            ->assertJsonPath('data.accountBalances.0.balance', '750.00')
            ->assertJsonPath('data.partnerExpensePayables.0.settledAmount', '250.00')
            ->assertJsonPath('data.partnerExpensePayables.0.outstandingPayable', '0.00');

        // Two journal legs from approval plus two settlement cash rows.
        $this->assertSame(4, FinanceTransaction::query()->count());
        $this->assertSame(0, FinanceTransaction::query()
            ->whereIn('category', [
                FinanceTransaction::CATEGORY_OPERATING_EXPENSE,
                FinanceTransaction::CATEGORY_PARTNER_REIMBURSEMENT,
            ])
            ->count());
    }

    public function test_settlement_idempotency_prevents_duplicate_cash_payments(): void
    {
        [, $submitter] = $this->partnerUser('Partner One');
        [, $approver] = $this->partnerUser('Partner Two');
        $account = $this->account();
        $superAdmin = $this->superAdmin();

        $expense = $this->submit($submitter);
        $this->approve($approver, $expense)->assertOk();

        $payload = [
            'account_id' => $account->id,
            'amount' => '100.00',
            'settlement_date' => '2026-11-18',
            'idempotency_key' => 'payout-2026-11-18-1',
        ];

        $first = $this->actingAs($superAdmin, 'sanctum')
            ->postJson("/api/admin/finance/partner-expenses/{$expense->id}/settle", $payload)
            ->assertCreated()
            ->assertJsonPath('replayed', false);

        $this->actingAs($superAdmin, 'sanctum')
            ->postJson("/api/admin/finance/partner-expenses/{$expense->id}/settle", $payload)
            ->assertOk()
            ->assertJsonPath('replayed', true)
            ->assertJsonPath('settlement.id', $first->json('settlement.id'))
            ->assertJsonPath('data.settledAmount', '100.00')
            ->assertJsonPath('data.outstandingAmount', '150.00');

        $this->assertSame(1, PartnerExpenseSettlement::query()->count());
        // Two approval journal legs plus one settlement cash row.
        $this->assertSame(3, FinanceTransaction::query()->count());

        // A genuinely new payment still posts normally and cannot exceed payable.
        $this->actingAs($superAdmin, 'sanctum')
            ->postJson("/api/admin/finance/partner-expenses/{$expense->id}/settle", [
                'account_id' => $account->id,
                'amount' => '150.00',
                'settlement_date' => '2026-11-18',
                'idempotency_key' => 'payout-2026-11-18-2',
            ])
            ->assertCreated()
            ->assertJsonPath('data.settledAmount', '250.00')
            ->assertJsonPath('data.outstandingAmount', '0.00')
            ->assertJsonPath('data.status', PartnerExpense::STATUS_SETTLED);

        $this->assertSame(2, PartnerExpenseSettlement::query()->count());
        $this->assertSame(4, FinanceTransaction::query()->count());
    }

    public function test_legacy_reimbursed_rows_remain_settled_without_double_counting(): void
    {
        $superAdmin = $this->superAdmin();
        $partner = Partner::create([
            'name' => 'Legacy Partner',
            'status' => Partner::STATUS_ACTIVE,
        ]);
        $account = $this->account();
        $ledger = app(FinanceLedgerService::class);

        // Path A legacy row: expense and cash were posted together.
        $result = $ledger->createTransaction([
            'account_id' => $account->id,
            'partner_id' => $partner->id,
            'category' => FinanceTransaction::CATEGORY_PARTNER_REIMBURSEMENT,
            'amount' => '500.00',
            'transaction_date' => '2026-11-05',
            'description' => 'Legacy partner reimbursement',
        ], $superAdmin, true);

        $legacy = PartnerExpense::create([
            'expense_number' => 'EXP-LEGACY-1',
            'expense_type' => 'partner',
            'category_id' => ExpenseCategory::query()
                ->where('expense_type', 'partner')
                ->value('id'),
            'created_by' => $superAdmin->id,
            'partner_id' => $partner->id,
            'amount' => '500.00',
            'expense_date' => '2026-11-05',
            'description' => 'Legacy expense paid by partner',
            'status' => PartnerExpense::STATUS_REIMBURSED,
            'finance_transaction_id' => $result['transaction']->id,
        ]);

        $legacy->refresh();
        $this->assertSame(50000, $legacy->settledAmountMinor());
        $this->assertSame(0, $legacy->outstandingAmountMinor());
        $this->assertSame(0, $ledger->recognizedPartnerExpenseMinor());
        $this->assertSame(0, $ledger->partnerExpensePayableMinor());
        $this->assertSame([], $ledger->partnerExpensePayableSummaries());

        $this->actingAs($superAdmin, 'sanctum')
            ->getJson('/api/admin/finance/reports/pnl?from=2026-11-01&to=2026-11-30')
            ->assertOk()
            ->assertJsonPath('summary.operatingExpenses', '500.00')
            ->assertJsonPath('summary.outstandingPartnerExpensePayable', '0.00');

        $line = collect(
            $this->actingAs($superAdmin, 'sanctum')
                ->getJson('/api/admin/finance/reports/pnl?from=2026-11-01&to=2026-11-30')
                ->json('lines')
        )->firstWhere('lineItem', 'Partner-paid expenses (recognized)');

        $this->assertSame('0.00', $line['amount']);
    }

    public function test_partner_one_submission_is_approved_by_partner_two_in_the_application(): void
    {
        [$partnerOne, $submitter] = $this->partnerUser('Partner One');
        [$partnerTwo, $approver] = $this->partnerUser('Partner Two');

        $expense = $this->submit($submitter);
        $message = $this->sentApprovalMessage($expense);

        // WhatsApp goes only to the other partner's registered number and
        // points at the existing authenticated screen, not an approval token.
        $this->assertSame('91'.$partnerTwo->phone, $message['to']);
        $this->assertNotSame('91'.$partnerOne->phone, $message['to']);
        $this->assertSame('sutantra_partner_expense_approval', $message['template']);
        $this->assertCount(7, $message['parameters']);
        foreach (['Expense ID: '.$expense->id, '250.00', '10 Nov 2026', 'Courier charges', 'Partner One'] as $needle) {
            $this->assertStringContainsString($needle, $message['body']);
        }
        $this->assertStringContainsString(
            'https://app.example.test/admin/finance?tab=expenses&expense_id='.$expense->id,
            $message['body']
        );
        $this->assertSame(PartnerExpense::STATUS_PENDING, $expense->status);

        $this->actingAs($approver, 'sanctum')
            ->getJson("/api/admin/finance/partner-expenses/{$expense->id}")
            ->assertOk()
            ->assertJsonPath('data.id', $expense->id)
            ->assertJsonPath('data.canApproveOrReject', true);

        $this->approve($approver, $expense, 'Looks correct')
            ->assertOk()
            ->assertJsonPath('data.status', PartnerExpense::STATUS_APPROVED)
            ->assertJsonPath('data.approvalChannel', 'APPLICATION')
            ->assertJsonPath('data.approvalComment', 'Looks correct')
            ->assertJsonPath('data.canApproveOrReject', false);

        $expense->refresh();
        $this->assertSame(PartnerExpense::STATUS_APPROVED, $expense->status);
        $approvedAction = $expense->actions()->where('action', 'APPROVED')->firstOrFail();
        $this->assertSame('Looks correct', $approvedAction->meta['comment']);
        $this->assertSame(
            $partnerTwo->id,
            $approvedAction->actor_partner_id
        );
        $this->assertSame($approver->id, $approvedAction->actor_id);
        $this->assertSame('APPROVE', $approvedAction->meta['response']);
        $this->assertSame('APPLICATION', $approvedAction->meta['channel']);
    }

    public function test_partner_one_submission_is_rejected_by_partner_two_in_the_application(): void
    {
        [$partnerOne, $submitter] = $this->partnerUser('Partner One');
        [$partnerTwo, $approver] = $this->partnerUser('Partner Two');

        $expense = $this->submit($submitter);

        $this->reject($approver, $expense, 'Duplicate bill')
            ->assertOk()
            ->assertJsonPath('data.status', PartnerExpense::STATUS_REJECTED);

        $expense->refresh();
        $this->assertSame(PartnerExpense::STATUS_REJECTED, $expense->status);
        $rejectedAction = $expense->actions()->where('action', 'REJECTED')->firstOrFail();
        $this->assertSame('Duplicate bill', $rejectedAction->reason);
        $this->assertSame('Duplicate bill', $rejectedAction->meta['comment']);
        $this->assertSame($approver->id, $rejectedAction->actor_id);
        $this->assertSame($partnerTwo->id, $rejectedAction->actor_partner_id);
        $this->assertSame('REJECT', $rejectedAction->meta['response']);
        $this->assertSame('APPLICATION', $rejectedAction->meta['channel']);
    }

    public function test_partner_two_submission_is_approved_by_partner_one_in_the_application(): void
    {
        [$partnerOne, $approver] = $this->partnerUser('Partner One');
        [$partnerTwo, $submitter] = $this->partnerUser('Partner Two');

        $expense = $this->submit($submitter);
        $message = $this->sentApprovalMessage($expense);
        $this->assertSame('91'.$partnerOne->phone, $message['to']);

        $this->approve($approver, $expense)->assertOk();
        $this->assertSame(PartnerExpense::STATUS_APPROVED, $expense->fresh()->status);
        $this->assertSame(
            $partnerOne->id,
            $expense->actions()->where('action', 'APPROVED')->value('actor_partner_id')
        );
    }

    public function test_partner_two_submission_is_rejected_by_partner_one_in_the_application(): void
    {
        [$partnerOne, $approver] = $this->partnerUser('Partner One');
        [, $submitter] = $this->partnerUser('Partner Two');

        $expense = $this->submit($submitter);
        $this->reject($approver, $expense, 'Not approved')->assertOk();
        $this->assertSame(PartnerExpense::STATUS_REJECTED, $expense->fresh()->status);
        $this->assertSame(
            $partnerOne->id,
            $expense->actions()->where('action', 'REJECTED')->value('actor_partner_id')
        );
    }

    public function test_submitting_partner_cannot_approve_or_reject_even_with_manipulated_requests(): void
    {
        [$partnerOne, $submitter] = $this->partnerUser('Partner One');
        [$partnerTwo] = $this->partnerUser('Partner Two');

        $expense = $this->submit($submitter, [
            'partner_id' => $partnerTwo->id,
            'actor_partner_id' => $partnerTwo->id,
        ]);

        $this->assertSame($partnerOne->id, $expense->partner_id);

        $this->approve($submitter, $expense)->assertUnprocessable()->assertJsonValidationErrors('approval');
        $this->reject($submitter, $expense, 'Self rejection')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('approval');

        $this->actingAs($submitter, 'sanctum')
            ->postJson("/api/admin/finance/partner-expenses/{$expense->id}/approve", [
                'partner_id' => $partnerTwo->id,
                'approver_partner_id' => $partnerTwo->id,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('approval');

        $this->assertSame(PartnerExpense::STATUS_PENDING, $expense->fresh()->status);
        $this->assertSame(0, $expense->actions()->whereIn('action', ['APPROVED', 'REJECTED'])->count());
    }

    public function test_only_authenticated_active_other_partner_can_respond(): void
    {
        [$partnerOne, $submitter] = $this->partnerUser('Partner One');
        [$partnerTwo, $approver] = $this->partnerUser('Partner Two');
        $expense = $this->submit($submitter);

        $this->actingAs($submitter, 'sanctum')
            ->getJson("/api/admin/finance/partner-expenses/{$expense->id}")
            ->assertJsonPath('data.canApproveOrReject', false);
        $this->actingAs($approver, 'sanctum')
            ->getJson("/api/admin/finance/partner-expenses/{$expense->id}")
            ->assertJsonPath('data.canApproveOrReject', true);
        $this->actingAs($this->admin('No Partner'), 'sanctum')
            ->getJson("/api/admin/finance/partner-expenses/{$expense->id}")
            ->assertJsonPath('data.canApproveOrReject', false);
        $this->actingAs($this->superAdmin(), 'sanctum')
            ->getJson("/api/admin/finance/partner-expenses/{$expense->id}")
            ->assertJsonPath('data.canApproveOrReject', false);

        $this->approve($this->admin('No Partner'), $expense)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('approval');
        $this->approve($this->superAdmin(), $expense)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('approval');

        $approver->update(['is_active' => false]);
        $this->approve($approver->fresh(), $expense)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('approval');
        $approver->update(['is_active' => true]);

        $partnerTwo->update(['status' => Partner::STATUS_INACTIVE]);
        $this->approve($approver->fresh(), $expense)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('approval');
        $partnerTwo->update(['status' => Partner::STATUS_ACTIVE]);

        $this->approve($approver->fresh(), $expense)->assertOk();
        $this->assertSame(PartnerExpense::STATUS_APPROVED, $expense->fresh()->status);
    }

    public function test_third_active_partner_fails_closed_and_no_notification_is_sent(): void
    {
        [, $submitter] = $this->partnerUser('Partner One');
        [, $approver] = $this->partnerUser('Partner Two');
        [, $third] = $this->partnerUser('Partner Three');

        $expense = $this->submit($submitter);

        Http::assertNothingSent();
        $this->approve($approver, $expense)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('approval');
        $this->reject($third, $expense, 'Wrong approver')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('approval');
        $this->assertSame(PartnerExpense::STATUS_PENDING, $expense->fresh()->status);
    }

    public function test_cancelled_expense_cannot_be_responded_to(): void
    {
        [, $submitter] = $this->partnerUser('Partner One');
        [, $approver] = $this->partnerUser('Partner Two');
        $expense = $this->submit($submitter);

        $this->actingAs($submitter, 'sanctum')
            ->postJson("/api/admin/finance/partner-expenses/{$expense->id}/cancel")
            ->assertOk()
            ->assertJsonPath('data.status', PartnerExpense::STATUS_CANCELLED);

        $this->approve($approver, $expense)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('expense');
        $this->reject($approver, $expense, 'Too late')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('expense');
        $this->assertSame(PartnerExpense::STATUS_CANCELLED, $expense->fresh()->status);
    }

    public function test_duplicate_and_invalid_in_app_responses_are_rejected(): void
    {
        [, $submitter] = $this->partnerUser('Partner One');
        [, $approver] = $this->partnerUser('Partner Two');
        $expense = $this->submit($submitter);

        $this->approve($approver, $expense)->assertOk();
        $this->approve($approver, $expense)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('expense');
        $this->reject($approver, $expense, 'Too late')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('expense');

        $expense->refresh();
        $this->assertSame(PartnerExpense::STATUS_APPROVED, $expense->status);
        $this->assertSame(0, $expense->actions()->where('action', 'REJECTED')->count());
        $this->assertSame(1, $expense->actions()->whereIn('action', ['APPROVED', 'REJECTED'])->count());
    }

    public function test_partner_identity_uses_login_phone_not_user_id_or_partner_name(): void
    {
        [$partner, $submitter] = $this->partnerUser('Partner One', '+91 98000 00001');
        [$approverPartner, $approver] = $this->partnerUser('Partner Two', '9800000002');

        $partner->update(['phone' => '98000 00001']);
        $submitter->update(['phone' => '+91-98000-00001']);

        // The authoritative partner row has no user_id link at all, and the two
        // phone formats still resolve to the same 10-digit login identity.
        $this->assertNull($partner->fresh()->user_id);
        $expense = $this->submit($submitter->fresh());

        $this->assertSame($partner->id, $expense->partner_id);
        $this->assertSame('Partner One', $expense->partner?->name);
        $this->approve($approver->fresh(), $expense)->assertOk();
        $this->assertSame(
            $approverPartner->id,
            (int) $expense->actions()->where('action', 'APPROVED')->value('actor_partner_id')
        );
    }

    public function test_country_code_on_partner_phone_matches_local_login_phone(): void
    {
        [$partnerOne, $submitterOne] = $this->partnerUser('Partner One', '9800000011');
        [, $approverOne] = $this->partnerUser('Partner Two', '9800000012');
        $partnerOne->update(['phone' => '+91 98000 00011']);

        $expense = $this->submit($submitterOne->fresh());
        $this->assertSame($partnerOne->id, $expense->partner_id);
        $this->approve($approverOne, $expense)->assertOk();
    }

    public function test_country_code_on_login_phone_matches_local_partner_phone(): void
    {
        [$partnerTwo, $submitterTwo] = $this->partnerUser('Partner One', '9800000021');
        [, $approverTwo] = $this->partnerUser('Partner Two', '9800000022');
        $submitterTwo->update(['phone' => '91-98000-00021']);

        $expense = $this->submit($submitterTwo->fresh());
        $this->assertSame($partnerTwo->id, $expense->partner_id);
        $this->approve($approverTwo, $expense)->assertOk();
    }

    public function test_unmatched_login_phone_returns_diagnostic_and_logs_reason(): void
    {
        Log::spy();
        $this->partnerUser('Partner Two', '9800000032');
        $orphan = $this->admin('Partner Without Record', ['phone' => '9800000099']);

        $response = $this->actingAs($orphan, 'sanctum')
            ->postJson('/api/admin/finance/partner-expenses', $this->payload())
            ->assertUnprocessable()
            ->assertJsonValidationErrors('partner_id');

        $this->assertStringContainsString(
            'registered login phone number does not match an active partner record',
            $response->json('errors.partner_id.0')
        );
        $this->assertSame(0, PartnerExpense::query()->count());

        Log::shouldHaveReceived('warning')
            ->once()
            ->withArgs(function (string $message, array $context): bool {
                return $message === 'Partner expense identity lookup failed'
                    && $context['reason'] === 'no_active_partner_match';
            });
    }

    public function test_action_flags_match_own_other_and_terminal_expenses(): void
    {
        [$ownPartner, $submitter] = $this->partnerUser('Partner One');
        [$otherPartner, $approver] = $this->partnerUser('Partner Two');

        $pending = $this->submit($submitter);

        $this->actingAs($submitter, 'sanctum')
            ->getJson("/api/admin/finance/partner-expenses/{$pending->id}")
            ->assertOk()
            ->assertJsonPath('data.canCancel', true)
            ->assertJsonPath('data.canApproveOrReject', false);

        $this->actingAs($approver, 'sanctum')
            ->getJson("/api/admin/finance/partner-expenses/{$pending->id}")
            ->assertOk()
            ->assertJsonPath('data.canCancel', false)
            ->assertJsonPath('data.canApproveOrReject', true);

        $this->approve($approver, $pending)->assertOk();

        $this->actingAs($approver, 'sanctum')
            ->getJson("/api/admin/finance/partner-expenses/{$pending->id}")
            ->assertOk()
            ->assertJsonPath('data.canCancel', false)
            ->assertJsonPath('data.canApproveOrReject', false);

        $rejected = $this->submit($submitter);
        $this->reject($approver, $rejected, 'Duplicate')->assertOk();
        $this->actingAs($approver, 'sanctum')
            ->getJson("/api/admin/finance/partner-expenses/{$rejected->id}")
            ->assertOk()
            ->assertJsonPath('data.canCancel', false)
            ->assertJsonPath('data.canApproveOrReject', false);

        $cancelled = $this->submit($submitter);
        $this->actingAs($submitter, 'sanctum')
            ->postJson("/api/admin/finance/partner-expenses/{$cancelled->id}/cancel")
            ->assertOk();
        $this->actingAs($submitter, 'sanctum')
            ->getJson("/api/admin/finance/partner-expenses/{$cancelled->id}")
            ->assertOk()
            ->assertJsonPath('data.canCancel', false)
            ->assertJsonPath('data.canApproveOrReject', false);

        $this->assertSame($ownPartner->id, $pending->partner_id);
        $this->assertSame($otherPartner->id, $rejected->actions()->where('action', 'REJECTED')->value('actor_partner_id'));
    }

    public function test_only_submitting_partner_can_cancel_using_phone_identity(): void
    {
        [$partner, $submitter] = $this->partnerUser('Partner One', '9800000041');
        [, $other] = $this->partnerUser('Partner Two', '9800000042');
        $expense = $this->submit($submitter);

        $this->actingAs($other, 'sanctum')
            ->postJson("/api/admin/finance/partner-expenses/{$expense->id}/cancel")
            ->assertUnprocessable()
            ->assertJsonValidationErrors('expense');

        $this->assertSame(PartnerExpense::STATUS_PENDING, $expense->fresh()->status);

        $this->actingAs($submitter, 'sanctum')
            ->postJson("/api/admin/finance/partner-expenses/{$expense->id}/cancel", ['reason' => 'Entered twice'])
            ->assertOk()
            ->assertJsonPath('data.status', PartnerExpense::STATUS_CANCELLED);

        $expense->refresh();
        $cancelAction = $expense->actions()->where('action', 'CANCELLED')->firstOrFail();
        $this->assertNotNull($cancelAction->created_at);
        $this->assertSame($submitter->id, $cancelAction->actor_id);
        $this->assertSame($partner->id, $cancelAction->actor_partner_id);
    }

    public function test_public_approval_link_endpoints_no_longer_exist(): void
    {
        [, $submitter] = $this->partnerUser('Partner One');
        $this->partnerUser('Partner Two');
        $expense = $this->submit($submitter);
        $token = str_repeat('a', 64);

        $this->getJson("/api/partner-expense-approvals/{$token}")->assertNotFound();
        $this->postJson("/api/partner-expense-approvals/{$token}/respond", ['decision' => 'APPROVE'])
            ->assertNotFound();
        $this->assertSame(PartnerExpense::STATUS_PENDING, $expense->fresh()->status);
    }

    public function test_business_bank_paid_expense_credits_bank_without_partner_payable(): void
    {
        [$partner, $submitter] = $this->partnerUser('Partner One');
        [, $approver] = $this->partnerUser('Partner Two');
        $account = $this->account();

        $expense = $this->submit($submitter, [
            'expense_category' => 'Business Travel',
            'funded_by' => PartnerExpense::FUNDED_BY_BUSINESS_BANK,
            'account_id' => $account->id,
            'reference' => 'BILL-5000',
            'amount' => '5000.00',
            'description' => 'Flight tickets paid from business bank',
        ]);

        $this->approve($approver, $expense)
            ->assertOk()
            ->assertJsonPath('data.fundedBy', PartnerExpense::FUNDED_BY_BUSINESS_BANK)
            ->assertJsonPath('data.postingStatus', PartnerExpense::POSTING_POSTED)
            ->assertJsonPath('data.outstandingAmount', '0.00');

        $this->assertDatabaseHas('finance_transactions', [
            'reference_type' => PartnerExpense::class,
            'reference_id' => $expense->id,
            'journal_role' => 'DEBIT',
            'category' => FinanceTransaction::CATEGORY_PARTNER_EXPENSE_ACCRUAL,
            'ledger_account' => 'Operating Expenses - BUSINESS TRAVEL',
            'counter_account' => 'Main Bank',
            'direction' => FinanceTransaction::DIRECTION_DEBIT,
            'amount' => '5000.00',
            'is_cash_effect' => 0,
        ]);
        $this->assertDatabaseHas('finance_transactions', [
            'reference_type' => PartnerExpense::class,
            'reference_id' => $expense->id,
            'journal_role' => 'CREDIT',
            'category' => FinanceTransaction::CATEGORY_PARTNER_EXPENSE_ACCRUAL,
            'ledger_account' => 'Main Bank',
            'counter_account' => 'Operating Expenses - BUSINESS TRAVEL',
            'direction' => FinanceTransaction::DIRECTION_CREDIT,
            'amount' => '5000.00',
            'account_id' => $account->id,
            'is_cash_effect' => 1,
        ]);
        $this->assertSame(0, FinanceTransaction::query()
            ->where('category', FinanceTransaction::CATEGORY_PARTNER_EXPENSE_PAYABLE)
            ->count());
        $this->assertSame(
            -400000,
            app(FinanceLedgerService::class)->accountBalanceMinor($account->refresh())
        );

        $ledger = $this->actingAs($approver, 'sanctum')
            ->getJson('/api/admin/finance/transactions?type=EXPENSE')
            ->assertOk();
        $this->assertSame(1, $ledger->json('meta.total'));
        $this->assertStringContainsString('BILL-5000', (string) $ledger->json('data.0.transaction'));
        $this->assertSame('Partner One', $ledger->json('data.0.partner'));
        $this->assertSame(-1, $ledger->json('data.0.sign'));

        $pnl = $this->actingAs($approver, 'sanctum')
            ->getJson('/api/admin/finance/reports/pnl?from=2026-11-01&to=2026-11-30')
            ->assertOk();
        // The expense is counted once: from the subledger, not twice from cash.
        $this->assertSame('5000.00', $pnl->json('summary.operatingExpenses'));
        $this->assertSame('0.00', $pnl->json('summary.outstandingPartnerExpensePayable'));
    }

    public function test_business_advance_paid_expense_adjusts_advance_without_cash_or_payable(): void
    {
        [$partner, $submitter] = $this->partnerUser('Partner One');
        [, $approver] = $this->partnerUser('Partner Two');
        $account = $this->account();

        $expense = $this->submit($submitter, [
            'funded_by' => PartnerExpense::FUNDED_BY_BUSINESS_ADVANCE,
            'account_id' => $account->id,
            'amount' => '1200.00',
        ]);

        $this->approve($approver, $expense)->assertOk();

        $this->assertDatabaseHas('finance_transactions', [
            'reference_type' => PartnerExpense::class,
            'reference_id' => $expense->id,
            'journal_role' => 'CREDIT',
            'category' => FinanceTransaction::CATEGORY_PARTNER_EXPENSE_ADVANCE,
            'ledger_account' => 'Partner Advance - Partner One',
            'direction' => FinanceTransaction::DIRECTION_CREDIT,
            'amount' => '1200.00',
            'partner_id' => $partner->id,
            'is_cash_effect' => 0,
        ]);
        $this->assertSame(0, FinanceTransaction::query()
            ->where('category', FinanceTransaction::CATEGORY_PARTNER_EXPENSE_PAYABLE)
            ->count());
        $this->assertSame(
            100000,
            app(FinanceLedgerService::class)->accountBalanceMinor($account->refresh())
        );
    }

    public function test_posting_is_idempotent_and_journal_legs_cannot_be_reversed_individually(): void
    {
        [, $submitter] = $this->partnerUser('Partner One');
        [, $approver] = $this->partnerUser('Partner Two');
        $superAdmin = $this->superAdmin();

        $expense = $this->submit($submitter);
        $this->approve($approver, $expense)->assertOk();

        $ledger = app(FinanceLedgerService::class);
        $first = $ledger->postPartnerExpenseApproval($expense->fresh(), $approver);
        $second = $ledger->postPartnerExpenseApproval($expense->fresh(), $superAdmin);

        // The approval already posted the pair; both later calls replay it.
        $this->assertTrue($first['replayed']);
        $this->assertTrue($second['replayed']);
        $this->assertSame($first['debit']->id, $second['debit']->id);
        $this->assertSame($first['credit']->id, $second['credit']->id);
        $this->assertSame(2, FinanceTransaction::query()->count());

        $this->approve($approver, $expense->fresh())
            ->assertUnprocessable()
            ->assertJsonValidationErrors('expense');
        $this->assertSame(2, FinanceTransaction::query()->count());

        $this->actingAs($superAdmin, 'sanctum')
            ->postJson("/api/admin/finance/transactions/{$first['debit']->id}/reverse", [
                'reason' => 'Trying to reverse one leg',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('transaction');
        $this->assertSame(2, FinanceTransaction::query()->count());
    }

}
