<?php

namespace App\Models;

use App\Models\Concerns\HasBusinessCode;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Partner extends Model
{
    use HasBusinessCode;
    use HasFactory;

    public const STATUS_ACTIVE = 'ACTIVE';
    public const STATUS_INACTIVE = 'INACTIVE';

    protected $fillable = [
        'partner_code', 'name', 'user_id', 'phone', 'email', 'status',
        'joined_on', 'notes', 'created_by', 'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'joined_on' => 'date',
        ];
    }

    protected function businessCodeColumn(): string
    {
        return 'partner_code';
    }

    protected function businessCodePrefix(): string
    {
        return (string) config('identification.master.prefixes.partner');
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

    /**
     * The currently effective ownership rule. Profit share rules remain the
     * single source of truth; no duplicated percentage is stored on partners.
     */
    public function activeShareRule()
    {
        $today = now()->toDateString();

        return $this->hasOne(ProfitShareRule::class, 'partner_id')
            ->where('is_active', true)
            ->where('effective_from', '<=', $today)
            ->where(function ($query) use ($today): void {
                $query->whereNull('effective_to')->orWhere('effective_to', '>=', $today);
            })
            ->orderByDesc('effective_from')
            ->orderByDesc('id');
    }

    public function currentOwnershipPercentage(): ?string
    {
        return $this->activeShareRule?->share_percentage;
    }
}
