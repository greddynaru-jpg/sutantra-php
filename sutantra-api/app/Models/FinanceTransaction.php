<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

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
    public const CATEGORY_PARTNER_LOAN_IN = 'PARTNER_LOAN_IN';
    public const CATEGORY_PARTNER_LOAN_OUT = 'PARTNER_LOAN_OUT';
    public const CATEGORY_PARTNER_LOAN_REPAYMENT = 'PARTNER_LOAN_REPAYMENT';
    public const CATEGORY_PROFIT_DISTRIBUTION = 'PROFIT_DISTRIBUTION';
    public const CATEGORY_REVERSAL = 'REVERSAL';
    public const CATEGORY_ADJUSTMENT = 'ADJUSTMENT';

    protected $fillable = [
        'transaction_number', 'account_id', 'partner_id', 'category', 'direction',
        'amount', 'transaction_date', 'description', 'reference_type', 'reference_id',
        'payment_method', 'status', 'reversal_of_id', 'reversal_reason',
        'idempotency_key', 'created_by',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'transaction_date' => 'date',
        ];
    }

    public function account()
    {
        return $this->belongsTo(FinanceAccount::class, 'account_id');
    }

    public function partner()
    {
        return $this->belongsTo(Partner::class, 'partner_id');
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function reversedTransaction()
    {
        return $this->belongsTo(self::class, 'reversal_of_id');
    }

    public function reversals()
    {
        return $this->hasMany(self::class, 'reversal_of_id');
    }
}
