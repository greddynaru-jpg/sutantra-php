<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Read-only view of Partner Expenses action history.
 *
 * The live schema has no separate action table; short action names are stored
 * in finance_audit_logs with entity_type = partner_expense_action. This keeps
 * the existing workflow code and tests unchanged.
 */
class PartnerExpenseAction extends Model
{
    protected $table = 'finance_audit_logs';

    public $timestamps = false;

    protected $fillable = [
        'partner_expense_id',
        'action',
        'actor_id',
        'actor_partner_id',
        'from_status',
        'to_status',
        'reason',
        'meta',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'before' => 'array',
            'after' => 'array',
            'created_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::addGlobalScope('partner_expense', static function (Builder $builder): void {
            $builder->where('finance_audit_logs.entity_type', 'partner_expense_action');
        });
    }

    public function newQuery($excludeDeleted = true)
    {
        return parent::newQuery($excludeDeleted)
            ->select('finance_audit_logs.*')
            ->selectRaw('finance_audit_logs.entity_id as partner_expense_id');
    }

    public function expense(): BelongsTo
    {
        return $this->belongsTo(PartnerExpense::class, 'entity_id');
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }

    public function getPartnerExpenseIdAttribute(mixed $value): mixed
    {
        return $value ?? $this->entity_id;
    }

    public function setPartnerExpenseIdAttribute(mixed $value): void
    {
        $this->attributes['entity_id'] = $value;
    }

    public function getActorPartnerIdAttribute(mixed $value): mixed
    {
        if ($value !== null) {
            return $value;
        }

        return $this->meta['actor_partner_id'] ?? null;
    }

    public function getActorPartnerAttribute(): ?Partner
    {
        $partnerId = $this->actor_partner_id;

        return $partnerId === null ? null : Partner::find($partnerId);
    }

    public function getFromStatusAttribute(mixed $value): mixed
    {
        return $value ?? ($this->before['status'] ?? null);
    }

    public function getToStatusAttribute(mixed $value): mixed
    {
        return $value ?? ($this->after['status'] ?? null);
    }

    public function getMetaAttribute(mixed $value): ?array
    {
        if (is_array($value)) {
            return $value;
        }

        $meta = $this->after['meta'] ?? null;

        return is_array($meta) ? $meta : null;
    }
}
