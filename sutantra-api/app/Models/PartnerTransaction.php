<?php

namespace App\Models;

use App\Models\Concerns\HasTransactionNumber;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Partner ledger transaction.
 *
 * The transaction number is allocated by the centralized
 * TransactionNumberService using the PTR- prefix.
 */
class PartnerTransaction extends Model
{
    use HasFactory;
    use HasTransactionNumber;

    protected $fillable = [
        'transaction_number',
        'partner_id',
        'transaction_type_id',
        'expense_id',
        'transaction_date',
        'amount',
        'description',
        'status',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'transaction_date' => 'date',
            'amount' => 'decimal:2',
        ];
    }

    protected function transactionNumberColumn(): string
    {
        return 'transaction_number';
    }

    protected function transactionNumberType(): string
    {
        return 'partner_transaction';
    }

    public function partner(): BelongsTo
    {
        return $this->belongsTo(Partner::class);
    }

    public function transactionType(): BelongsTo
    {
        return $this->belongsTo(PartnerTransactionType::class, 'transaction_type_id');
    }

    public function expense(): BelongsTo
    {
        return $this->belongsTo(PartnerExpense::class, 'expense_id');
    }

    public function payments(): HasMany
    {
        return $this->hasMany(PartnerTransactionPayment::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
