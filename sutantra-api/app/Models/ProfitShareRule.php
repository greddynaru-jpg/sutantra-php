<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ProfitShareRule extends Model
{
    protected $fillable = [
        'rule_key', 'partner_id', 'share_percentage', 'effective_from',
        'effective_to', 'is_active', 'created_by',
    ];

    protected function casts(): array
    {
        return [
            'share_percentage' => 'decimal:2',
            'effective_from' => 'date',
            'effective_to' => 'date',
            'is_active' => 'boolean',
        ];
    }

    public function partner()
    {
        return $this->belongsTo(Partner::class, 'partner_id');
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function scopeEffectiveOn($query, string $date)
    {
        return $query->where('is_active', true)
            ->whereDate('effective_from', '<=', $date)
            ->where(function ($q) use ($date) {
                $q->whereNull('effective_to')
                    ->orWhereDate('effective_to', '>=', $date);
            });
    }
}
