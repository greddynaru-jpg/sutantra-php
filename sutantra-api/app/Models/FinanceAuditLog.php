<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class FinanceAuditLog extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'action', 'entity_type', 'entity_id', 'actor_id',
        'before', 'after', 'reason', 'ip_address', 'user_agent', 'created_at',
    ];

    protected function casts(): array
    {
        return [
            'before' => 'array',
            'after' => 'array',
            'created_at' => 'datetime',
        ];
    }

    public function actor()
    {
        return $this->belongsTo(User::class, 'actor_id');
    }
}
