<?php

namespace App\Models;

use App\Models\Scopes\ExcludeTestFinanceTransactions;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;

class FinanceTransaction extends Model
{
    public const DIRECTION_DEBIT = 'DEBIT';
    public const DIRECTION_CREDIT = 'CREDIT';

    public const STATUS_POSTED = 'POSTED';
    public const STATUS_REVERSED = 'REVERSED';

    public const CATEGORY_REVENUE_RECEIPT = 'REVENUE_RECEIPT';
    public const CATEGORY_REFUND = 'REFUND';
    public const CATEGORY_CAPITAL_CONTRIBUTION = 'CAPITAL_CONTRIBUTION';
    public const CATEGORY_OPERATING_EXPENSE = 'OPERATING_EXPENSE';
    public const CATEGORY_PARTNER_REIMBURSEMENT = 'PARTNER_REIMBURSEMENT';
    public const CATEGORY_PARTNER_WITHDRAWAL = 'PARTNER_WITHDRAWAL';
    public const CATEGORY_PARTNER_WITHDRAWAL_RETURN = 'PARTNER_WITHDRAWAL_RETURN';
    public const CATEGORY_PARTNER_EXPENSE_SETTLEMENT = 'PARTNER_EXPENSE_SETTLEMENT';
    public const CATEGORY_PARTNER_LOAN_IN = 'PARTNER_LOAN_IN';
    public const CATEGORY_PARTNER_LOAN_OUT = 'PARTNER_LOAN_OUT';
    public const CATEGORY_PARTNER_LOAN_REPAYMENT = 'PARTNER_LOAN_REPAYMENT';
    public const CATEGORY_PROFIT_DISTRIBUTION = 'PROFIT_DISTRIBUTION';
    public const CATEGORY_REVERSAL = 'REVERSAL';
    public const CATEGORY_ADJUSTMENT = 'ADJUSTMENT';

    // Internal, non-cash journal categories used when posting approved
    // partner expenses. They are never accepted from client transaction forms.
    public const CATEGORY_PARTNER_EXPENSE_ACCRUAL = 'PARTNER_EXPENSE_ACCRUAL';
    public const CATEGORY_PARTNER_EXPENSE_PAYABLE = 'PARTNER_EXPENSE_PAYABLE';
    public const CATEGORY_PARTNER_EXPENSE_ADVANCE = 'PARTNER_EXPENSE_ADVANCE';

    public const JOURNAL_DEBIT = 'DEBIT';
    public const JOURNAL_CREDIT = 'CREDIT';

    protected $fillable = [
        'transaction_number',
        'account_id',
        'partner_id',
        'category',
        'direction',
        'amount',
        'currency',
        'transaction_date',
        'description',
        'reference_type',
        'reference_id',
        'payment_method',
        'posting_key',
        'journal_group_id',
        'journal_role',
        'ledger_account',
        'counter_account',
        'source_reference',
        'is_cash_effect',
        'is_journal',
        'is_test',
        'status',
        'reversal_of_id',
        'reversal_reason',
        'idempotency_key',
        'created_by',
    ];

    protected $appends = [
        'debit_account',
        'credit_account',
        'original_reference',
        'posting_status',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'transaction_date' => 'date',
            'is_cash_effect' => 'boolean',
            'is_journal' => 'boolean',
            'is_test' => 'boolean',
        ];
    }

    /** TEMPORARY: keep test postings out of production reports by default. */
    protected static function booted(): void
    {
        static::addGlobalScope(new ExcludeTestFinanceTransactions());
    }

    /**
     * Balanced journal rows are stored as two legs in this same ledger table.
     * Each row still exposes the full debit/credit pair for list and View.
     */
    public function getDebitAccountAttribute(): ?string
    {
        if ($this->journal_role === self::JOURNAL_DEBIT) {
            return $this->ledger_account;
        }
        if ($this->journal_role === self::JOURNAL_CREDIT) {
            return $this->counter_account;
        }
        return null;
    }

    public function getCreditAccountAttribute(): ?string
    {
        if ($this->journal_role === self::JOURNAL_DEBIT) {
            return $this->counter_account;
        }
        if ($this->journal_role === self::JOURNAL_CREDIT) {
            return $this->ledger_account;
        }
        return null;
    }

    public function getOriginalReferenceAttribute(): ?string
    {
        return $this->source_reference;
    }

    public function getPostingStatusAttribute(): string
    {
        return (string) $this->status;
    }

    public function account()
    {
        return $this->belongsTo(FinanceAccount::class, 'account_id');
    }

    /** Polymorphic source of the posting (for example, PartnerExpense). */
    public function reference(): MorphTo
    {
        return $this->morphTo();
    }

    public function partner()
    {
        return $this->belongsTo(Partner::class);
    }

    public function reversalOf()
    {
        return $this->belongsTo(self::class, 'reversal_of_id');
    }

    public function reversals()
    {
        return $this->hasMany(self::class, 'reversal_of_id');
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
