<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PartnerLoan extends Model
{
    public const DIRECTION_IN = 'IN';
    public const DIRECTION_OUT = 'OUT';

    public const STATUS_OPEN = 'OPEN';
    public const STATUS_CLOSED = 'CLOSED';

    protected $fillable = [
        'loan_number', 'partner_id', 'account_id', 'direction', 'principal',
        'interest_rate', 'started_on', 'due_on', 'status', 'reference',
        'notes', 'created_by',
    ];

    protected function casts(): array
    {
        return [
            'principal' => 'decimal:2',
            'interest_rate' => 'decimal:2',
            'started_on' => 'date',
            'due_on' => 'date',
        ];
    }

    public function partner()
    {
        return $this->belongsTo(Partner::class, 'partner_id');
    }

    public function account()
    {
        return $this->belongsTo(FinanceAccount::class, 'account_id');
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function transactions()
    {
        return $this->morphMany(FinanceTransaction::class, 'reference');
    }
}
