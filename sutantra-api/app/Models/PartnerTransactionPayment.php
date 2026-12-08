<?php

namespace App\Models;

use App\Models\Concerns\HasTransactionNumber;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Payment recorded against a partner ledger transaction.
 *
 * The payment number is allocated by the centralized
 * TransactionNumberService using the PTP- prefix.
 */
class PartnerTransactionPayment extends Model
{
    use HasFactory;
    use HasTransactionNumber;

    protected $fillable = [
        'partner_transaction_id',
        'payment_number',
        'payment_date',
        'amount',
        'payment_method',
        'account_id',
        'transaction_reference',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'payment_date' => 'date',
            'amount' => 'decimal:2',
        ];
    }

    protected function transactionNumberColumn(): string
    {
        return 'payment_number';
    }

    protected function transactionNumberType(): string
    {
        return 'partner_transaction_payment';
    }

    public function partnerTransaction(): BelongsTo
    {
        return $this->belongsTo(PartnerTransaction::class);
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(FinanceAccount::class, 'account_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
