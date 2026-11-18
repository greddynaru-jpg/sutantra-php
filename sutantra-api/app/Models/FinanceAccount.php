<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class FinanceAccount extends Model
{
    public const TYPE_BANK = 'BANK';
    public const TYPE_CASH = 'CASH';
    public const TYPE_UPI = 'UPI';
    public const TYPE_WALLET = 'WALLET';
    public const TYPE_OTHER = 'OTHER';

    protected $fillable = [
        'name', 'type', 'account_number_last4', 'ifsc', 'opening_balance',
        'currency', 'is_active', 'created_by', 'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'opening_balance' => 'decimal:2',
            'is_active' => 'boolean',
        ];
    }

    public function transactions()
    {
        return $this->hasMany(FinanceTransaction::class, 'account_id');
    }

    public function loans()
    {
        return $this->hasMany(PartnerLoan::class, 'account_id');
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function updater()
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
}
