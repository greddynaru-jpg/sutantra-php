<?php

namespace App\Models;

use App\Models\Concerns\HasTransactionNumber;
use App\Models\Scopes\ExcludeTestFinanceTransactions;
use App\Services\Finance\Money;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A payment recorded against an approved expense.
 *
 * This model is intentionally scoped to the Expense Payments module. It reads
 * and writes the existing expense_payments table only; expense identification,
 * status and amount remain owned by the Expenses module.
 */
class ExpensePayment extends Model
{
    use HasTransactionNumber;

    protected $table = 'expense_payments';

    public const STATUS_PENDING = 'PENDING';
    public const STATUS_APPROVED = 'APPROVED';
    public const STATUS_REJECTED = 'REJECTED';

    public const PAID_BY_BUSINESS = 'BUSINESS';
    public const PAID_BY_PARTNER = 'PARTNER';

    public const PAYMENT_METHODS = ['CASH', 'BANK', 'UPI', 'CARD', 'OTHER'];

    public const POSTING_PENDING = 'PENDING';
    public const POSTING_POSTED = 'POSTED';
    public const POSTING_FAILED = 'FAILED';
    public const POSTING_REVERSED = 'REVERSED';

    protected $fillable = [
        'expense_id',
        'payment_date',
        'amount',
        'payment_method',
        'transaction_reference',
        'paid_by',
        'partner_id',
        'account_id',
        'status',
        'created_by',
        'approved_by',
        'approved_at',
        'posting_status',
        'finance_transaction_id',
        'reversal_transaction_id',
        'posting_error',
        'notes',
        'idempotency_key',
        'is_test',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'payment_date' => 'date',
            'approved_at' => 'datetime',
            'is_test' => 'boolean',
        ];
    }

    protected function transactionNumberColumn(): string
    {
        return 'payment_number';
    }

    protected function transactionNumberType(): string
    {
        return 'payment';
    }

    /** Zero-value rows are legacy payment-method captures, not payments. */
    protected static function booted(): void
    {
        static::addGlobalScope('real_expense_payments', static function (Builder $builder): void {
            $builder->where('expense_payments.amount', '>', 0);
        });
    }

    public function scopeApproved(Builder $query): void
    {
        $query->where('expense_payments.status', self::STATUS_APPROVED);
    }

    /** Approved, un-reversed payments are the only rows that reduce payable. */
    public function scopeValid(Builder $query): void
    {
        $query->where('expense_payments.status', self::STATUS_APPROVED)
            ->whereNull('expense_payments.reversal_transaction_id');
    }

    public function isValidApproved(): bool
    {
        return $this->status === self::STATUS_APPROVED
            && $this->reversal_transaction_id === null
            && Money::toMinor($this->amount) > 0;
    }

    public function expense(): BelongsTo
    {
        return $this->belongsTo(PartnerExpense::class, 'expense_id');
    }

    public function partner(): BelongsTo
    {
        return $this->belongsTo(Partner::class);
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(FinanceAccount::class, 'account_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function transaction(): BelongsTo
    {
        return $this->belongsTo(FinanceTransaction::class, 'finance_transaction_id')
            ->withoutGlobalScope(ExcludeTestFinanceTransactions::class);
    }

    public function reversalTransaction(): BelongsTo
    {
        return $this->belongsTo(FinanceTransaction::class, 'reversal_transaction_id')
            ->withoutGlobalScope(ExcludeTestFinanceTransactions::class);
    }
}
