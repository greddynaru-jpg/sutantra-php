<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Reference master for partner transaction categories.
 *
 * Rows are seeded per deployment (CONTRIBUTION, WITHDRAWAL, REIMBURSEMENT).
 * This model only exposes the existing table; it does not change its shape.
 */
class PartnerTransactionType extends Model
{
    use HasFactory;

    protected $fillable = [
        'code', 'name', 'direction', 'is_active',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
        ];
    }

    public function transactions(): HasMany
    {
        return $this->hasMany(PartnerTransaction::class, 'transaction_type_id');
    }
}
