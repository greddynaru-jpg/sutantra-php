<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ProfitAllocationPartner extends Model
{
    protected $fillable = [
        'profit_allocation_id', 'partner_id', 'share_percentage',
        'allocated_amount', 'distribution_transaction_id',
    ];

    protected function casts(): array
    {
        return [
            'share_percentage' => 'decimal:2',
            'allocated_amount' => 'decimal:2',
        ];
    }

    public function allocation()
    {
        return $this->belongsTo(ProfitAllocation::class, 'profit_allocation_id');
    }

    public function partner()
    {
        return $this->belongsTo(Partner::class, 'partner_id');
    }

    public function distributionTransaction()
    {
        return $this->belongsTo(FinanceTransaction::class, 'distribution_transaction_id');
    }
}
