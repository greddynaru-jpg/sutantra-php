<?php

namespace App\Services\Finance;

use App\Models\ExpenseCategory;
use App\Models\FinanceAccount;
use App\Models\FinanceAuditLog;
use App\Models\FinanceTransaction;
use App\Models\Scopes\ExcludeTestFinanceTransactions;
use App\Models\PartnerExpense;
use App\Models\PartnerExpenseAction;
use App\Models\PartnerExpenseSettlement;
use App\Models\User;
use App\Support\ImageUploadService;
use App\Support\IndianFormat;
use App\Services\Identification\TransactionNumberService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Accrual-lite partner-paid business expenses.
 *
 * - Submission creates a pending record (no financial effect).
 * - Approval by another active partner recognizes the operating expense and
 *   creates/increases partner payable with no bank/cash movement.
 * - Rejection records a reason and has no financial effect.
 * - Settlement is a separate cash transaction that reduces payable and
 *   business cash/bank but does not create another business expense.
 * - Corrections/reversals preserve history; duplicate postings are guarded.
 */
final class PartnerExpenseService
{
    public const PAYMENT_MODES = ['CASH', 'BANK', 'UPI', 'CARD', 'OTHER'];

    public function __construct(
        private readonly FinanceLedgerService $ledger,
        private readonly FinanceAuditService $audit,
        private readonly PartnerExpenseApprovalService $approval,
        private readonly FinanceTestingSettingService $settings,
        private readonly TransactionNumberService $numbers,
        private readonly ?ImageUploadService $images = null
    ) {
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{expense: PartnerExpense, replayed: bool}
     */
    public function create(array $data, User $actor): array
    {
        $key = $this->normalizeIdempotency($data['idempotency_key'] ?? null, $actor);
        if ($key !== null) {
            $existing = PartnerExpense::query()->where('idempotency_key', $key)->first();
            if ($existing !== null) {
                return ['expense' => $this->load($existing), 'replayed' => true];
            }
        }

        // The submitter is always derived from the authenticated session. A
        // client-supplied partner_id is never trusted.
        $partner = $this->approval->linkedActivePartner($actor);
        if ($partner === null) {
            $this->fail(
                'Your registered login phone number does not match an active partner record. Ask an administrator to correct the partner phone.',
                'partner_id'
            );
        }

        $attachmentPath = $this->storeAttachment($data['bill_attachment'] ?? null);
        $category = $this->category($data['category_id'] ?? null, $data['expense_category'] ?? null);
        $paymentMode = $this->paymentMode($data['payment_mode'] ?? null);
        $fundedBy = $this->fundedBy($data['funded_by'] ?? null);
        $fundingAccountId = $this->fundingAccountId($data, $fundedBy);
        $isTest = $this->settings->isTesting();

        $payload = [
            // Always allocated by the centralized transaction-number service.
            'expense_number' => $this->numbers->generateExpenseNumber(),
            'expense_type' => 'partner',
            'category_id' => $category->id,
            'partner_id' => $partner->id,
            'amount' => Money::format($data['amount'] ?? 0),
            'expense_date' => $data['expense_date'],
            'description' => $this->requiredString($data['description'] ?? null, 'description', 'Description is required.'),
            'vendor_name' => $this->nullableString($data['vendor_name'] ?? null),
            'reference' => $this->nullableString($data['reference'] ?? null),
            'bill_attachment_path' => $attachmentPath,
            'notes' => $this->nullableString($data['notes'] ?? null),
            'status' => PartnerExpense::STATUS_PENDING,
            'created_by' => $actor->id,
            // TEMPORARY: tag at submission so later config changes never turn a
            // test transaction into a production one (or vice versa).
            'is_test' => $isTest,
            'idempotency_key' => $key,
        ];

        try {
            $expense = DB::transaction(function () use ($payload, $actor, $paymentMode, $fundedBy, $fundingAccountId, $isTest) {
                // Ordinary expense creation must not insert into expense_payments.
                // Payment history starts empty; explicit Record Payment owns it.
                $expense = PartnerExpense::create($payload);
                $this->recordAction($expense, 'SUBMITTED', $actor, null, null, PartnerExpense::STATUS_PENDING, null, [
                    'channel' => 'APPLICATION',
                    'test_mode' => $isTest,
                    'expense_category' => $expense->expense_category,
                    'payment_mode' => $paymentMode,
                    'funded_by' => $fundedBy,
                    'account_id' => $fundingAccountId,
                ]);
                $this->audit->record('PARTNER_EXPENSE_SUBMITTED', 'partner_expense', $expense->id, $actor, null, $this->snapshot($expense));
                return $expense;
            });
        } catch (UniqueConstraintViolationException $exception) {
            if ($key !== null) {
                $existing = PartnerExpense::query()->where('idempotency_key', $key)->first();
                if ($existing !== null) {
                    return ['expense' => $this->load($existing), 'replayed' => true];
                }
            }
            throw $exception;
        }

        return ['expense' => $this->load($expense), 'replayed' => false];
    }

    public function approve(PartnerExpense $expense, User $actor, ?string $comment = null): PartnerExpense
    {
        return $this->respond($expense, $actor, true, $comment);
    }

    public function reject(PartnerExpense $expense, User $actor, string $reason): PartnerExpense
    {
        $reason = trim($reason);
        if ($reason === '') {
            $this->fail('A rejection reason is required.', 'reason');
        }

        return $this->respond($expense, $actor, false, $reason);
    }

    /**
     * Record an in-app decision. Authorization is re-checked inside the row
     * lock, so neither a manipulated request nor a stale UI can bypass it.
     */
    private function respond(PartnerExpense $expense, User $actor, bool $approved, ?string $comment): PartnerExpense
    {
        $comment = $this->nullableString($comment);

        // Approval is authoritative and commits on its own. Accounting posting
        // is a separate linked operation below; an incomplete mapping is recorded
        // on the expense for review instead of rolling back a valid decision.
        $decided = DB::transaction(function () use ($expense, $actor, $approved, $comment) {
            $locked = PartnerExpense::query()->whereKey($expense->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== PartnerExpense::STATUS_PENDING) {
                $this->fail('Only a pending expense can be approved or rejected.', 'expense');
            }

            // The submitting partner is rejected here in production; in TEMPORARY
            // testing mode the service permits the submitter to decide their own
            // expense. The returned partner is always the authenticated actor.
            $approver = $this->approval->assertActorCanRespond($locked, $actor);
            $isTest = (bool) $locked->is_test;
            $approvalMode = $approved
                ? ($isTest ? PartnerExpense::APPROVAL_MODE_TESTING_SELF : PartnerExpense::APPROVAL_MODE_PRODUCTION_DUAL)
                : null;

            $before = $this->snapshot($locked);
            $from = $locked->status;
            $decision = $approved ? 'APPROVE' : 'REJECT';
            $locked->update([
                'status' => $approved ? PartnerExpense::STATUS_APPROVED : PartnerExpense::STATUS_REJECTED,
                'posting_status' => $approved ? PartnerExpense::POSTING_PENDING : PartnerExpense::POSTING_NOT_REQUIRED,
                'posting_error' => null,
            ]);
            $locked->refresh();

            $this->recordAction(
                $locked,
                $approved ? 'APPROVED' : 'REJECTED',
                $actor,
                $approver->id,
                $from,
                $locked->status,
                $comment,
                [
                    'channel' => 'APPLICATION',
                    'response' => $decision,
                    'approver_name' => $approver->name,
                    'actor_name' => $actor->name,
                    'comment' => $comment,
                    'test_mode' => $isTest,
                    'approval_mode' => $approvalMode,
                ]
            );
            $this->audit->record(
                $approved ? 'PARTNER_EXPENSE_APPROVED' : 'PARTNER_EXPENSE_REJECTED',
                'partner_expense',
                $locked->id,
                $actor,
                $before,
                $this->snapshot($locked),
                $comment
            );

            return $locked;
        });

        if ($approved) {
            $this->postApprovalAccounting($decided->fresh(), $actor);
        }

        return $this->load($decided->fresh());
    }

    /**
     * Post the approved expense to the existing ledger. The expense remains
     * approved even when accounting data is incomplete; the reason is stored on
     * the expense for administrative review.
     */
    private function postApprovalAccounting(PartnerExpense $expense, User $actor): void
    {
        try {
            $this->ledger->postPartnerExpenseApproval($expense, $actor);
        } catch (ValidationException $exception) {
            $message = $exception->validator->errors()->first()
                ?: 'Accounting information is incomplete.';
            $this->markPostingFailure($expense, $message);
        } catch (\Throwable $exception) {
            report($exception);
            $this->markPostingFailure($expense, 'Accounting posting failed; retry after review.');
        }
    }

    private function markPostingFailure(PartnerExpense $expense, string $message): void
    {
        $expense->forceFill([
            'posting_status' => PartnerExpense::POSTING_FAILED,
            'posting_error' => substr($message, 0, 500),
        ])->save();

        $this->audit->record(
            'PARTNER_EXPENSE_POSTING_FAILED',
            'partner_expense',
            $expense->id,
            null,
            null,
            ['posting_error' => substr($message, 0, 500)]
        );
    }

    /**
     * Record a settlement (partial or full). Posts exactly one non-expense cash
     * ledger transaction that reduces business cash/bank and partner payable.
     *
     * @param  array<string, mixed>  $data
     */
    public function settle(PartnerExpense $expense, User $actor, array $data): PartnerExpenseSettlement
    {
        $accountId = (int) ($data['account_id'] ?? 0);
        $amountMinor = Money::toMinor($data['amount'] ?? 0);
        $settlementDate = (string) ($data['settlement_date'] ?? IndianFormat::todayIso());
        $notes = $this->nullableString($data['notes'] ?? null);
        $idempotencyKey = $this->nullableString($data['idempotency_key'] ?? null);

        if ($accountId <= 0) {
            $this->fail('A settlement account is required.', 'account_id');
        }
        $account = FinanceAccount::query()->find($accountId);
        if ($account === null) {
            $this->fail('The selected account does not exist.', 'account_id');
        }
        if ($amountMinor <= 0) {
            $this->fail('Settlement amount must be greater than zero.', 'amount');
        }

        if ($idempotencyKey !== null) {
            $existing = PartnerExpenseSettlement::query()
                ->where('expense_id', $expense->id)
                ->where('idempotency_key', $idempotencyKey)
                ->first();

            if ($existing !== null) {
                return $existing->load(['account:id,name', 'transaction:id,transaction_number']);
            }
        }

        try {
            $settlement = DB::transaction(function () use ($expense, $actor, $account, $amountMinor, $settlementDate, $notes, $idempotencyKey) {
                $locked = PartnerExpense::query()->whereKey($expense->id)->lockForUpdate()->firstOrFail();

                if ($idempotencyKey !== null) {
                    $existing = PartnerExpenseSettlement::query()
                        ->where('expense_id', $locked->id)
                        ->where('idempotency_key', $idempotencyKey)
                        ->first();

                    if ($existing !== null) {
                        return $existing;
                    }
                }

                if (! in_array($locked->status, [PartnerExpense::STATUS_APPROVED, PartnerExpense::STATUS_PARTIALLY_SETTLED], true)) {
                    $this->fail('Only an approved expense with outstanding payable can be settled.', 'expense');
                }

                $outstanding = $locked->outstandingAmountMinor();
                if ($outstanding <= 0) {
                    $this->fail('This expense has no outstanding payable.', 'expense');
                }
                if ($amountMinor > $outstanding) {
                    $this->fail('Settlement amount cannot exceed the outstanding payable.', 'amount');
                }

                $settlement = PartnerExpenseSettlement::create([
                    'expense_id' => $locked->id,
                    'partner_id' => $locked->partner_id,
                    'account_id' => $account->id,
                    'amount' => Money::fromMinor($amountMinor),
                    'payment_date' => $settlementDate,
                    'payment_method' => $locked->payment_mode ?: 'CASH',
                    'paid_by' => 'PARTNER',
                    'status' => 'APPROVED',
                    'approved_by' => $actor->id,
                    'approved_at' => now(),
                    'idempotency_key' => $idempotencyKey,
                    'notes' => $notes,
                    'created_by' => $actor->id,
                    'is_test' => (bool) $locked->is_test,
                ]);

                $result = $this->ledger->createTransaction([
                    'account_id' => $account->id,
                    'partner_id' => $locked->partner_id,
                    'category' => FinanceTransaction::CATEGORY_PARTNER_EXPENSE_SETTLEMENT,
                    'amount' => Money::fromMinor($amountMinor),
                    'transaction_date' => $settlementDate,
                    'description' => substr('Settlement for partner expense #'.$locked->id.': '.$locked->description, 0, 255),
                    'reference_type' => PartnerExpenseSettlement::class,
                    'reference_id' => $settlement->id,
                    'idempotency_key' => 'partner-expense-settlement:'.$settlement->id,
                    'is_test' => (bool) $locked->is_test,
                ], $actor, $actor->isSuperAdmin());

                $settlement->update(['finance_transaction_id' => $result['transaction']->id]);

                $settledMinor = $this->settlementLedgerTotalMinor($locked->id);
                $total = Money::toMinor($locked->amount);
                $before = $this->snapshot($locked);
                $from = $locked->status;
                $locked->update([
                    'status' => $settledMinor >= $total ? PartnerExpense::STATUS_SETTLED : PartnerExpense::STATUS_PARTIALLY_SETTLED,
                ]);
                $locked->refresh();

                $this->recordAction($locked, 'SETTLED', $actor, null, $from, $locked->status, $notes, [
                    'settlement_id' => $settlement->id,
                    'amount' => Money::fromMinor($amountMinor),
                    'account_id' => $account->id,
                ]);
                $this->audit->record('PARTNER_EXPENSE_SETTLED', 'partner_expense', $locked->id, $actor, $before, $this->snapshot($locked));

                return $settlement;
            });
        } catch (UniqueConstraintViolationException $exception) {
            if ($idempotencyKey !== null) {
                $existing = PartnerExpenseSettlement::query()
                    ->where('expense_id', $expense->id)
                    ->where('idempotency_key', $idempotencyKey)
                    ->first();

                if ($existing !== null) {
                    return $existing->load(['account:id,name', 'transaction:id,transaction_number']);
                }
            }

            throw $exception;
        }

        return $settlement->load(['account:id,name', 'transaction:id,transaction_number']);
    }

    public function reverseSettlement(PartnerExpenseSettlement $settlement, User $actor, string $reason): PartnerExpenseSettlement
    {
        $reason = trim($reason);
        if ($reason === '') {
            $this->fail('A reversal reason is required.', 'reason');
        }

        return DB::transaction(function () use ($settlement, $actor, $reason) {
            $lockedSettlement = PartnerExpenseSettlement::query()->whereKey($settlement->id)->lockForUpdate()->firstOrFail();

            if ($lockedSettlement->reversal_transaction_id !== null || $lockedSettlement->reversed_at !== null) {
                $this->fail('This settlement has already been reversed.', 'settlement');
            }
            if ($lockedSettlement->finance_transaction_id === null) {
                $this->fail('This settlement has no posted cash transaction to reverse.', 'settlement');
            }

            $tx = FinanceTransaction::withoutGlobalScope(ExcludeTestFinanceTransactions::class)
                ->find($lockedSettlement->finance_transaction_id);
            if ($tx === null) {
                $this->fail('The settlement cash transaction could not be found.', 'settlement');
            }

            $reversal = $this->ledger->reverseTransaction($tx, $actor, $reason);

            $expense = PartnerExpense::query()->whereKey($lockedSettlement->expense_id)->lockForUpdate()->firstOrFail();
            $before = $this->snapshot($expense);
            $from = $expense->status;

            // Only approved/partially/settled expenses are reversible in this way.
            $lockedSettlement->update([
                'status' => 'REJECTED',
                'reversal_transaction_id' => $reversal->id,
                'reversal_reason' => $reason,
                'reversed_by' => $actor->id,
                'reversed_at' => now(),
            ]);

            $settledMinor = $this->settlementLedgerTotalMinor($expense->id);
            $total = Money::toMinor($expense->amount);
            $newStatus = $settledMinor >= $total
                ? PartnerExpense::STATUS_SETTLED
                : ($settledMinor > 0 ? PartnerExpense::STATUS_PARTIALLY_SETTLED : PartnerExpense::STATUS_APPROVED);

            $expense->update(['status' => $newStatus]);
            $expense->refresh();

            $this->recordAction($expense, 'SETTLEMENT_REVERSED', $actor, null, $from, $expense->status, $reason, [
                'settlement_id' => $lockedSettlement->id,
                'reversal_transaction_id' => $reversal->id,
            ]);
            $this->audit->record('PARTNER_EXPENSE_SETTLEMENT_REVERSED', 'partner_expense', $expense->id, $actor, $before, $this->snapshot($expense), $reason);

            return $lockedSettlement->fresh(['account:id,name', 'transaction:id,transaction_number', 'reversalTransaction:id,transaction_number']);
        });
    }

    public function cancel(PartnerExpense $expense, User $actor, ?string $reason = null): PartnerExpense
    {
        return DB::transaction(function () use ($expense, $actor, $reason) {
            $locked = PartnerExpense::query()->whereKey($expense->id)->lockForUpdate()->firstOrFail();

            // Cancellation is only available while the expense awaits in-app approval.
            if ($locked->status !== PartnerExpense::STATUS_PENDING) {
                $this->fail('Only a pending expense can be cancelled.', 'expense');
            }

            // Identity comes from the authenticated login phone, not from a
            // client payload or a legacy user_id link on the partner row.
            $actorPartner = $this->approval->linkedActivePartner($actor);
            if ($actorPartner === null || (int) $actorPartner->id !== (int) $locked->partner_id) {
                $this->fail('Only the submitting partner can cancel this expense.', 'expense');
            }

            $hasActiveSettlement = PartnerExpenseSettlement::query()
                ->where('expense_id', $locked->id)
                ->where('status', 'APPROVED')
                ->whereNull('reversal_transaction_id')
                ->where('amount', '>', 0)
                ->exists();

            if ($hasActiveSettlement) {
                $this->fail('A settled expense cannot be cancelled.', 'expense');
            }

            $before = $this->snapshot($locked);
            $from = $locked->status;
            $locked->update([
                'status' => PartnerExpense::STATUS_CANCELLED,
                'posting_status' => PartnerExpense::POSTING_NOT_REQUIRED,
                'posting_error' => null,
            ]);
            $locked->refresh();

            $this->recordAction($locked, 'CANCELLED', $actor, $actorPartner->id, $from, $locked->status, $reason ? trim($reason) : null);
            $this->audit->record('PARTNER_EXPENSE_CANCELLED', 'partner_expense', $locked->id, $actor, $before, $this->snapshot($locked), $reason);

            return $this->load($locked);
        });
    }

    public function reverseLegacy(PartnerExpense $expense, User $actor, string $reason): PartnerExpense
    {
        $reason = trim($reason);
        if ($reason === '') {
            $this->fail('A reversal reason is required.', 'reason');
        }

        return DB::transaction(function () use ($expense, $actor, $reason) {
            $locked = PartnerExpense::query()->whereKey($expense->id)->lockForUpdate()->firstOrFail();

            // Legacy Path A correction: reimbursed via PARTNER_REIMBURSEMENT cash tx.
            if ($locked->status !== PartnerExpense::STATUS_REIMBURSED && !($locked->status === PartnerExpense::STATUS_SETTLED && $locked->finance_transaction_id !== null)) {
                $this->fail('Only a legacy reimbursed expense can be corrected through this action.', 'expense');
            }
            if ($locked->reversal_transaction_id !== null || $locked->status === PartnerExpense::STATUS_REVERSED) {
                $this->fail('This expense has already been corrected.', 'expense');
            }
            if ($locked->finance_transaction_id === null) {
                $this->fail('No ledger transaction is linked to this expense.', 'expense');
            }

            $tx = FinanceTransaction::withoutGlobalScope(ExcludeTestFinanceTransactions::class)
                ->find($locked->finance_transaction_id);
            if ($tx === null) {
                $this->fail('The linked ledger transaction could not be found.', 'expense');
            }

            $reversal = $this->ledger->reverseTransaction($tx, $actor, $reason);

            $before = $this->snapshot($locked);
            $from = $locked->status;
            $locked->update([
                'status' => PartnerExpense::STATUS_REVERSED,
                'reversal_transaction_id' => $reversal->id,
            ]);
            $locked->refresh();

            $this->recordAction($locked, 'REVERSED', $actor, null, $from, $locked->status, $reason, [
                'reversal_transaction_id' => $reversal->id,
            ]);
            $this->audit->record('PARTNER_EXPENSE_REVERSED', 'partner_expense', $locked->id, $actor, $before, $this->snapshot($locked), $reason);

            return $this->load($locked);
        });
    }

    public function load(PartnerExpense $expense): PartnerExpense
    {
        return $expense->load([
            'partner:id,name,user_id,status,partner_code',
            'category:id,name,expense_type',
            'account:id,name',
            'transaction:id,transaction_number,category',
            'reversalTransaction:id,transaction_number',
            'journalTransactions:id,transaction_number,journal_role,journal_group_id,ledger_account,counter_account,source_reference,amount,status,created_at',
            'actions.actor:id,name',
            'settlements.account:id,name',
            'settlements.transaction:id,transaction_number',
            'settlements.reversalTransaction:id,transaction_number',
            'settlements.creator:id,name',
        ]);
    }

    // ── Internal helpers ──────────────────────────────────────────────

    /**
     * Resolve the category selected in the expense form.
     *
     * The current form submits the database ID so business and partner
     * categories resolve to the same row the user saw. Name-based lookup is
     * kept only for older clients; both paths require an active category.
     */
    private function category(mixed $id, mixed $name): ExpenseCategory
    {
        $query = ExpenseCategory::query()->where('is_active', true);

        if ($id !== null && $id !== '') {
            $category = $query->whereKey((int) $id)->first();
        } else {
            $name = trim((string) $name);
            $category = $name === '' ? null : $query->where('name', $name)->first();
        }

        if ($category === null) {
            $this->fail('The selected expense category is not available.', 'category_id');
        }

        return $category;
    }

    private function paymentMode(mixed $value): string
    {
        $mode = strtoupper(trim((string) ($value ?? '')));
        if ($mode === '' || ! in_array($mode, self::PAYMENT_MODES, true)) {
            $this->fail('A valid payment mode is required (CASH, BANK, UPI, CARD, OTHER).', 'payment_mode');
        }
        return $mode;
    }

    private function fundedBy(mixed $value): string
    {
        $fundedBy = strtoupper(trim((string) ($value ?? '')));
        if ($fundedBy === '') {
            // Historical clients and older records pre-date this field.
            return PartnerExpense::FUNDED_BY_PARTNER;
        }
        if (! in_array($fundedBy, PartnerExpense::FUNDED_BY_OPTIONS, true)) {
            $this->fail('A valid payment source is required.', 'funded_by');
        }
        return $fundedBy;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function fundingAccountId(array $data, string $fundedBy): ?int
    {
        if ($fundedBy === PartnerExpense::FUNDED_BY_PARTNER) {
            // A partner-funded expense must not imply a business bank movement.
            return null;
        }

        $accountId = (int) ($data['account_id'] ?? 0);
        if ($accountId <= 0) {
            $this->fail('An account is required for this payment source.', 'account_id');
        }
        $account = FinanceAccount::query()->find($accountId);
        if ($account === null || ! $account->is_active) {
            $this->fail('The selected account does not exist or is inactive.', 'account_id');
        }
        return $account->id;
    }

    private function requiredString(mixed $value, string $field, string $message): string
    {
        $value = trim((string) ($value ?? ''));
        if ($value === '') {
            $this->fail($message, $field);
        }
        return $value;
    }

    private function nullableString(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $value = trim((string) $value);
        return $value === '' ? null : $value;
    }

    private function normalizeIdempotency(mixed $key, User $actor): ?string
    {
        if ($key === null) {
            return null;
        }
        $key = trim((string) $key);
        return $key === '' ? null : $actor->id.':'.$key;
    }

    private function storeAttachment(mixed $file): ?string
    {
        if (! $file instanceof UploadedFile) {
            return null;
        }
        if ($this->images === null) {
            $this->fail('Receipt upload is not available.', 'bill_attachment');
        }
        return $this->images->store($file, 'finance/partner-expenses');
    }

    private function recordAction(
        PartnerExpense $expense,
        string $action,
        ?User $actor,
        ?int $actorPartnerId,
        ?string $fromStatus,
        ?string $toStatus,
        ?string $reason,
        ?array $meta = null
    ): void {
        $meta ??= [];
        if ($actorPartnerId !== null) {
            $meta['actor_partner_id'] = $actorPartnerId;
        }

        FinanceAuditLog::create([
            'action' => $action,
            'entity_type' => 'partner_expense_action',
            'entity_id' => $expense->id,
            'actor_id' => $actor?->id,
            'before' => ['status' => $fromStatus],
            'after' => ['status' => $toStatus, 'meta' => $meta],
            'reason' => $reason,
            'created_at' => now(),
        ]);
    }

    /**
     * Audit snapshots keep the same shape as before the schema simplification,
     * but the duplicated values are read from actions and ledger journal rows.
     *
     * @return array<string, mixed>
     */
    private function snapshot(PartnerExpense $expense): array
    {
        $submitted = $this->storedAction($expense, 'SUBMITTED');
        $approved = $this->storedAction($expense, 'APPROVED');
        $rejected = $this->storedAction($expense, 'REJECTED');
        $cancelled = $this->storedAction($expense, 'CANCELLED');
        $reimbursed = $this->storedAction($expense, 'REIMBURSED');
        $reversed = $this->storedAction($expense, 'REVERSED');

        $approvedMeta = is_array($approved?->meta) ? $approved->meta : [];
        $rejectedMeta = is_array($rejected?->meta) ? $rejected->meta : [];

        $journal = FinanceTransaction::withoutGlobalScope(ExcludeTestFinanceTransactions::class)
            ->where('reference_type', PartnerExpense::class)
            ->where('reference_id', $expense->id)
            ->where('is_journal', true)
            ->orderBy('id')
            ->first();

        $approvalMode = $approvedMeta['approval_mode'] ?? null;
        if ($approvalMode === null && $approved !== null) {
            $approvalMode = (bool) $expense->is_test
                && (int) ($approved->actor_partner_id ?? 0) === (int) $expense->partner_id
                ? PartnerExpense::APPROVAL_MODE_TESTING_SELF
                : PartnerExpense::APPROVAL_MODE_PRODUCTION_DUAL;
        }

        return array_merge(
            [
                'partner_id' => $expense->partner_id,
                'expense_category' => $expense->expense_category,
                'payment_mode' => $expense->payment_mode,
                'funded_by' => $expense->funded_by,
                'account_id' => $expense->account_id,
                'amount' => $expense->amount,
                'expense_date' => $expense->expense_date?->toDateString(),
                'description' => $expense->description,
                'vendor_name' => $expense->vendor_name,
                'reference' => $expense->reference,
                'bill_attachment_path' => $expense->bill_attachment_path,
                'posting_status' => $expense->posting_status,
                'is_test' => (bool) $expense->is_test,
                'status' => $expense->status,
                'finance_transaction_id' => $expense->finance_transaction_id,
            ],
            [
                'approval_mode' => $approvalMode,
                'posting_group_id' => $journal?->journal_group_id,
                'posted_at' => $journal?->created_at?->toISOString(),
                'submitted_at' => $submitted?->created_at?->toISOString(),
                'approved_by' => $approved?->actor_id,
                'approved_at' => $approved?->created_at?->toISOString(),
                'rejected_by' => $rejected?->actor_id,
                'rejected_at' => $rejected?->created_at?->toISOString(),
                'rejection_reason' => $rejected?->reason,
                'approval_comment' => $approvedMeta['comment'] ?? $approved?->reason
                    ?? $rejectedMeta['comment'] ?? $rejected?->reason,
                'reimbursed_by' => $reimbursed?->actor_id,
                'reimbursed_at' => $reimbursed?->created_at?->toISOString(),
                'reversed_by' => $reversed?->actor_id,
                'reversed_at' => $reversed?->created_at?->toISOString(),
                'reversal_reason' => $reversed?->reason,
                'cancelled_by' => $cancelled?->actor_id,
                'cancelled_at' => $cancelled?->created_at?->toISOString(),
            ]
        );
    }

    private function storedAction(PartnerExpense $expense, string $action): ?PartnerExpenseAction
    {
        return PartnerExpenseAction::query()
            ->where('entity_id', $expense->id)
            ->where('action', $action)
            ->orderByDesc('id')
            ->first();
    }

    /**
     * Active settlement total straight from the settlement ledger. Reversed
     * settlements stay in the table for history but are excluded here.
     */
    private function settlementLedgerTotalMinor(int $expenseId): int
    {
        return Money::toMinor(
            PartnerExpenseSettlement::query()
                ->where('expense_id', $expenseId)
                ->where('status', 'APPROVED')
                ->whereNull('reversal_transaction_id')
                ->sum('amount')
        );
    }

    private function fail(string $message, string $field): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }
}
