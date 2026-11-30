<?php

namespace App\Models;

use App\Models\Concerns\HasTransactionNumber;
use App\Models\Scopes\ExcludeTestFinanceTransactions;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Payment/settlement row for a partner expense.
 *
 * The live table is expense_payments. Legacy field names used by the existing
 * API are preserved through accessors and mutators so no workflow code changes.
 */
class PartnerExpenseSettlement extends Model
{
    use HasTransactionNumber;

    protected $table = 'expense_payments';

    protected $fillable = [
        'expense_id',
        'partner_id',
        'account_id',
        'amount',
        'payment_date',
        'payment_method',
        'transaction_reference',
        'paid_by',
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
        // Legacy aliases, mapped by mutators below.
        'partner_expense_id',
        'settlement_date',
        'reversal_reason',
        'reversed_by',
        'reversed_at',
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

    /** Zero-value rows are only method captures; they are not settlements. */
    protected static function booted(): void
    {
        static::addGlobalScope('real_payments', static function (Builder $builder): void {
            $builder->where('expense_payments.amount', '>', 0);
        });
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

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function getPartnerExpenseIdAttribute(mixed $value): mixed
    {
        return $value ?? $this->expense_id;
    }

    public function setPartnerExpenseIdAttribute(mixed $value): void
    {
        $this->attributes['expense_id'] = $value;
    }

    public function getSettlementDateAttribute(mixed $value): mixed
    {
        return $value ?? $this->payment_date;
    }

    public function setSettlementDateAttribute(mixed $value): void
    {
        $this->attributes['payment_date'] = $value;
    }

    public function getReversalReasonAttribute(mixed $value): ?string
    {
        $notes = (string) ($this->notes ?? '');
        if (str_starts_with($notes, 'Reversal: ')) {
            return substr($notes, strlen('Reversal: '));
        }

        return null;
    }

    public function setReversalReasonAttribute(mixed $value): void
    {
        if ($value !== null && trim((string) $value) !== '') {
            $this->attributes['notes'] = 'Reversal: '.trim((string) $value);
        }
    }

    public function getReversedAtAttribute(mixed $value): mixed
    {
        return $this->reversal_transaction_id !== null ? ($this->updated_at ?? $this->created_at) : null;
    }

    public function setReversedAtAttribute(mixed $value): void
    {
        // Derived from reversal_transaction_id; no live column exists.
    }

    public function getReversedByAttribute(mixed $value): mixed
    {
        return $value;
    }

    public function setReversedByAttribute(mixed $value): void
    {
        // Actor is recorded in the immutable finance audit history.
    }
}
