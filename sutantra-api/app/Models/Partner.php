<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Partner extends Model
{
    use HasFactory;

    public const STATUS_ACTIVE = 'ACTIVE';
    public const STATUS_INACTIVE = 'INACTIVE';

    protected $fillable = [
        'name', 'user_id', 'phone', 'email', 'status',
        'joined_on', 'notes', 'created_by', 'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'joined_on' => 'date',
        ];
    }

    public function user()
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function updater()
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    public function transactions()
    {
        return $this->hasMany(FinanceTransaction::class, 'partner_id');
    }

    public function loans()
    {
        return $this->hasMany(PartnerLoan::class, 'partner_id');
    }

    public function shareRules()
    {
        return $this->hasMany(ProfitShareRule::class, 'partner_id');
    }
}
