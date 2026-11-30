<?php

namespace App\Models;

use App\Models\Concerns\HasTransactionNumber;
use App\Models\Scopes\ExcludeTestFinanceTransactions;
use App\Services\Finance\Money;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Partner-paid business expense (accrual-lite).
 *
 * The workflow statuses below remain virtual. The live expenses table stores
 * only DRAFT/PENDING/APPROVED/REJECTED; settlement and reversal state comes
 * from expense_payments and the immutable finance audit history.
 */
class PartnerExpense extends Model
{
    use HasTransactionNumber;

    protected $table = 'expenses';

    // Current workflow statuses
    public const STATUS_SUBMITTED = 'SUBMITTED';
    public const STATUS_PENDING = 'PENDING';
    public const STATUS_APPROVED = 'APPROVED';
    public const STATUS_PARTIALLY_SETTLED = 'PARTIALLY_SETTLED';
    public const STATUS_SETTLED = 'SETTLED';
    public const STATUS_REJECTED = 'REJECTED';
    public const STATUS_CANCELLED = 'CANCELLED';

    // Legacy/compatibility statuses (mapped data or historical)
    public const STATUS_DRAFT = 'DRAFT';
    public const STATUS_REIMBURSED = 'REIMBURSED';
    public const STATUS_REVERSED = 'REVERSED';

    // Payment source. Historical rows pre-date the payments table and default
    // to PARTNER, which is also the only source that creates a partner payable.
    public const FUNDED_BY_PARTNER = 'PARTNER';
    public const FUNDED_BY_BUSINESS_BANK = 'BUSINESS_BANK';
    public const FUNDED_BY_BUSINESS_ADVANCE = 'BUSINESS_ADVANCE';

    public const FUNDED_BY_OPTIONS = [
        self::FUNDED_BY_PARTNER,
        self::FUNDED_BY_BUSINESS_BANK,
        self::FUNDED_BY_BUSINESS_ADVANCE,
    ];

    public const POSTING_PENDING = 'PENDING';
    public const POSTING_POSTED = 'POSTED';
    public const POSTING_FAILED = 'FAILED';
    public const POSTING_NOT_REQUIRED = 'NOT_REQUIRED';

    // TEMPORARY approval modes. Production remains the permanent dual-partner rule.
    public const APPROVAL_MODE_PRODUCTION_DUAL = 'PRODUCTION_DUAL';
    public const APPROVAL_MODE_TESTING_SELF = 'TESTING_SELF_APPROVED';

    public const RECOGNIZED_STATUSES = [
        self::STATUS_APPROVED,
        self::STATUS_PARTIALLY_SETTLED,
        self::STATUS_SETTLED,
    ];

    public const PENDING_STATUSES = [
        self::STATUS_PENDING,
        self::STATUS_SUBMITTED,
        self::STATUS_DRAFT,
    ];

    protected $fillable = [
        'expense_number',
        'expense_type',
        'category_id',
        'partner_id',
        'expense_date',
        'description',
        'amount',
        'vendor_name',
        'reference',
        'bill_attachment_path',
        'notes',
        'status',
        'created_by',
        'posting_status',
        'is_test',
        'posting_error',
        'idempotency_key',
        'finance_transaction_id',
        'reversal_transaction_id',
        // Accepted for API compatibility and mapped to payment/category rows.
        'expense_category',
        'payment_mode',
        'funded_by',
        'account_id',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'expense_date' => 'date',
            'is_test' => 'boolean',
        ];
    }

    protected function transactionNumberColumn(): string
    {
        return 'expense_number';
    }

    protected function transactionNumberType(): string
    {
        return 'expense';
    }

    private ?string $virtualExpenseCategory = null;
    private ?string $virtualPaymentMode = null;
    private ?string $virtualFundedBy = null;
    private ?int $virtualAccountId = null;
    private ?PartnerExpenseSettlement $initialPayment = null;
    private ?array $submissionMeta = null;

    public function partner(): BelongsTo
    {
        return $this->belongsTo(Partner::class);
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(ExpenseCategory::class, 'category_id');
    }

    /** The payment method capture row stored with the original submission. */
    public function initialPayment(): ?PartnerExpenseSettlement
    {
        if ($this->initialPayment !== null) {
            return $this->initialPayment;
        }

        if (! $this->exists) {
            return null;
        }

        return $this->initialPayment = PartnerExpenseSettlement::withoutGlobalScope('real_payments')
            ->where('expense_id', $this->id)
            ->orderBy('id')
            ->first();
    }

    /**
     * Submission-time funding metadata. New expenses no longer create a
     * zero-value payment row, so the SUBMITTED audit entry is the durable
     * source for payment method / funding source / business account.
     *
     * @return array<string, mixed>
     */
    private function submissionMeta(): array
    {
        if ($this->submissionMeta !== null) {
            return $this->submissionMeta;
        }

        if (! $this->exists) {
            return $this->submissionMeta = [];
        }

        $log = FinanceAuditLog::query()
            ->where('entity_type', 'partner_expense_action')
            ->where('entity_id', $this->id)
            ->where('action', 'SUBMITTED')
            ->orderBy('id')
            ->first();

        $after = is_array($log?->after) ? $log->after : [];
        $meta = $after['meta'] ?? [];

        return $this->submissionMeta = is_array($meta) ? $meta : [];
    }

    /** Optional account context, now stored on the initial payment row. */
    public function account(): BelongsTo
    {
        return $this->belongsTo(FinanceAccount::class, 'account_id');
    }

    /** Legacy Path A reimbursement transaction, if any. */
    public function transaction(): BelongsTo
    {
        return $this->belongsTo(FinanceTransaction::class, 'finance_transaction_id')
            ->withoutGlobalScope(ExcludeTestFinanceTransactions::class);
    }

    /** Legacy Path A reversal transaction, if any. */
    public function reversalTransaction(): BelongsTo
    {
        return $this->belongsTo(FinanceTransaction::class, 'reversal_transaction_id')
            ->withoutGlobalScope(ExcludeTestFinanceTransactions::class);
    }

    /** Balanced approval journal rows posted to the existing finance ledger. */
    public function journalTransactions(): HasMany
    {
        return $this->hasMany(FinanceTransaction::class, 'reference_id')
            ->withoutGlobalScope(ExcludeTestFinanceTransactions::class)
            ->where('reference_type', self::class)
            ->where('is_journal', true)
            ->orderBy('id');
    }

    public function actions(): HasMany
    {
        return $this->hasMany(PartnerExpenseAction::class, 'entity_id')->orderBy('id');
    }

    public function settlements(): HasMany
    {
        return $this->hasMany(PartnerExpenseSettlement::class, 'expense_id')->orderBy('id');
    }

    // ── Virtual status mapping ─────────────────────────────────────────

    public function getStatusAttribute(mixed $value): string
    {
        $persisted = (string) ($value ?? self::STATUS_PENDING);

        if ($persisted === self::STATUS_DRAFT || $persisted === self::STATUS_PENDING) {
            return $persisted;
        }

        if ($persisted === self::STATUS_APPROVED) {
            if ($this->isLegacyReimbursed()) {
                return self::STATUS_REIMBURSED;
            }

            $settled = $this->activeSettlementTotalMinor();
            $total = Money::toMinor($this->amount);

            if ($total > 0 && $settled >= $total) {
                return self::STATUS_SETTLED;
            }
            if ($settled > 0) {
                return self::STATUS_PARTIALLY_SETTLED;
            }

            return self::STATUS_APPROVED;
        }

        if ($persisted === self::STATUS_REJECTED) {
            if ($this->reversal_transaction_id !== null || $this->hasAction('REVERSED')) {
                return self::STATUS_REVERSED;
            }
            if ($this->hasAction('CANCELLED')) {
                return self::STATUS_CANCELLED;
            }

            return self::STATUS_REJECTED;
        }

        return $persisted;
    }

    public function setStatusAttribute(mixed $value): void
    {
        $status = (string) ($value ?? self::STATUS_PENDING);

        $this->attributes['status'] = match ($status) {
            self::STATUS_DRAFT => self::STATUS_DRAFT,
            self::STATUS_SUBMITTED, self::STATUS_PENDING => self::STATUS_PENDING,
            self::STATUS_APPROVED, self::STATUS_PARTIALLY_SETTLED,
            self::STATUS_SETTLED, self::STATUS_REIMBURSED => self::STATUS_APPROVED,
            self::STATUS_REJECTED, self::STATUS_CANCELLED,
            self::STATUS_REVERSED => self::STATUS_REJECTED,
            default => $status,
        };
    }

    private function hasAction(string $action): bool
    {
        if (! $this->exists) {
            return false;
        }

        return PartnerExpenseAction::query()
            ->where('entity_id', $this->id)
            ->where('action', $action)
            ->exists();
    }

    private function isLegacyReimbursed(): bool
    {
        if ($this->finance_transaction_id === null) {
            return false;
        }

        $transaction = FinanceTransaction::withoutGlobalScope(ExcludeTestFinanceTransactions::class)
            ->find($this->finance_transaction_id);

        return $transaction?->category === FinanceTransaction::CATEGORY_PARTNER_REIMBURSEMENT;
    }

    // ── Virtual legacy field mapping ───────────────────────────────────

    public function getExpenseCategoryAttribute(mixed $value): ?string
    {
        if ($this->virtualExpenseCategory !== null) {
            return $this->virtualExpenseCategory;
        }

        return $this->category?->name;
    }

    public function setExpenseCategoryAttribute(mixed $value): void
    {
        $this->virtualExpenseCategory = $value === null ? null : trim((string) $value);

        if ($this->virtualExpenseCategory !== null && $this->virtualExpenseCategory !== '') {
            // Legacy name-based assignment must resolve the same active
            // categories as the ID-based form, regardless of expense type.
            $categoryId = ExpenseCategory::query()
                ->where('is_active', true)
                ->where('name', $this->virtualExpenseCategory)
                ->value('id');

            if ($categoryId !== null) {
                $this->attributes['category_id'] = $categoryId;
            }
        }
    }

    public function getPaymentModeAttribute(mixed $value): ?string
    {
        if ($this->virtualPaymentMode !== null) {
            return $this->virtualPaymentMode;
        }

        $payment = $this->initialPayment();
        if ($payment?->payment_method !== null) {
            return $payment->payment_method;
        }

        $mode = $this->submissionMeta()['payment_mode'] ?? null;

        return $mode === null ? null : (string) $mode;
    }

    public function setPaymentModeAttribute(mixed $value): void
    {
        $this->virtualPaymentMode = $value === null ? null : trim((string) $value);
    }

    public function getFundedByAttribute(mixed $value): string
    {
        if ($this->virtualFundedBy !== null) {
            return $this->virtualFundedBy;
        }

        $payment = $this->initialPayment();
        if ($payment !== null) {
            if ($payment->paid_by === self::FUNDED_BY_PARTNER) {
                return self::FUNDED_BY_PARTNER;
            }

            $notes = (string) ($payment->notes ?? '');
            if (preg_match('/funded_by=([A-Z_]+)/', $notes, $matches) === 1) {
                return $matches[1];
            }

            return self::FUNDED_BY_BUSINESS_BANK;
        }

        $fundedBy = strtoupper(trim((string) ($this->submissionMeta()['funded_by'] ?? '')));

        return in_array($fundedBy, self::FUNDED_BY_OPTIONS, true) ? $fundedBy : self::FUNDED_BY_PARTNER;
    }

    public function setFundedByAttribute(mixed $value): void
    {
        $this->virtualFundedBy = $value === null ? null : trim((string) $value);
    }

    public function getAccountIdAttribute(mixed $value): ?int
    {
        if ($this->virtualAccountId !== null) {
            return $this->virtualAccountId;
        }

        $payment = $this->initialPayment();
        $accountId = $payment?->account_id ?? $this->submissionMeta()['account_id'] ?? null;

        return $accountId === null || $accountId === '' ? null : (int) $accountId;
    }

    public function setAccountIdAttribute(mixed $value): void
    {
        $this->virtualAccountId = $value === null || $value === '' ? null : (int) $value;
    }

    // ── Workflow helpers ───────────────────────────────────────────────

    public function isRecognized(): bool
    {
        if ($this->status === self::STATUS_REIMBURSED) {
            return false;
        }

        return in_array($this->status, self::RECOGNIZED_STATUSES, true);
    }

    public function isPendingApproval(): bool
    {
        return in_array($this->status, self::PENDING_STATUSES, true);
    }

    public function outstandingAmountMinor(): int
    {
        if (! $this->isPartnerFunded()) {
            return 0;
        }

        if (in_array($this->status, [
            self::STATUS_REJECTED,
            self::STATUS_CANCELLED,
            self::STATUS_REVERSED,
        ], true)) {
            return 0;
        }

        return max(0, Money::toMinor($this->amount) - $this->settledAmountMinor());
    }

    public function isPartnerFunded(): bool
    {
        return ($this->funded_by ?: self::FUNDED_BY_PARTNER) === self::FUNDED_BY_PARTNER;
    }

    /**
     * Settled amount in minor units. Approved expense_payments are authoritative.
     */
    public function settledAmountMinor(): int
    {
        if (! $this->isPartnerFunded()) {
            return Money::toMinor($this->amount);
        }

        if (in_array($this->status, [self::STATUS_SETTLED, self::STATUS_REIMBURSED], true)) {
            return Money::toMinor($this->amount);
        }

        if (in_array($this->status, [
            self::STATUS_REJECTED,
            self::STATUS_CANCELLED,
            self::STATUS_REVERSED,
            ...self::PENDING_STATUSES,
        ], true)) {
            return 0;
        }

        return $this->activeSettlementTotalMinor();
    }

    private function activeSettlementTotalMinor(): int
    {
        if (array_key_exists('active_settled_amount', $this->attributes)) {
            return Money::toMinor($this->attributes['active_settled_amount']);
        }

        if ($this->relationLoaded('settlements')) {
            $total = 0;

            foreach ($this->settlements as $settlement) {
                if ($settlement->status !== 'APPROVED' || $settlement->reversal_transaction_id !== null) {
                    continue;
                }

                $total += Money::toMinor($settlement->amount);
            }

            return $total;
        }

        if (! $this->exists) {
            return 0;
        }

        return Money::toMinor(
            PartnerExpenseSettlement::query()
                ->where('expense_id', $this->id)
                ->where('status', 'APPROVED')
                ->whereNull('reversal_transaction_id')
                ->sum('amount')
        );
    }
}
