<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ProfitAllocation extends Model
{
    public const STATUS_DRAFT = 'DRAFT';
    public const STATUS_FINALIZED = 'FINALIZED';
    public const STATUS_REVERSED = 'REVERSED';

    protected $fillable = [
        'allocation_number', 'period_start', 'period_end',
        'recognized_revenue', 'recorded_operating_expenses', 'operating_profit',
        'rule_key', 'status', 'distribution_account_id', 'notes',
        'reversal_of_id', 'reversal_reason',
        'created_by', 'finalized_by', 'finalized_at', 'reversed_by', 'reversed_at',
    ];

    protected function casts(): array
    {
        return [
            'period_start' => 'date',
            'period_end' => 'date',
            'recognized_revenue' => 'decimal:2',
            'recorded_operating_expenses' => 'decimal:2',
            'operating_profit' => 'decimal:2',
            'finalized_at' => 'datetime',
            'reversed_at' => 'datetime',
        ];
    }

    public function partners()
    {
        return $this->hasMany(ProfitAllocationPartner::class, 'profit_allocation_id');
    }

    public function distributionAccount()
    {
        return $this->belongsTo(FinanceAccount::class, 'distribution_account_id');
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function finalizer()
    {
        return $this->belongsTo(User::class, 'finalized_by');
    }

    public function reverser()
    {
        return $this->belongsTo(User::class, 'reversed_by');
    }

    /** The allocation this record was created to correct. */
    public function corrects()
    {
        return $this->belongsTo(self::class, 'reversal_of_id');
    }

    /** Allocations created to correct this one. */
    public function corrections()
    {
        return $this->hasMany(self::class, 'reversal_of_id');
    }
}
