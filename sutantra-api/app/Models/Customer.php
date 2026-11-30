<?php

namespace App\Models;

use App\Models\Concerns\HasBusinessCode;
use Illuminate\Database\Eloquent\Model;

class Customer extends Model
{
    use HasBusinessCode;

    public const STATUS_ACTIVE = 'ACTIVE';

    public const STATUS_INACTIVE = 'INACTIVE';

    protected $fillable = [
        'user_id', 'customer_code', 'name', 'phone', 'email', 'status',
        'billing_name', 'billing_phone', 'billing_email', 'billing_address',
        'billing_city', 'billing_state', 'billing_pincode',
        'delivery_same_as_billing', 'delivery_name', 'delivery_phone',
        'delivery_address', 'delivery_city', 'delivery_state', 'delivery_pincode',
        'notes', 'created_by', 'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'delivery_same_as_billing' => 'boolean',
        ];
    }

    protected function businessCodeColumn(): string
    {
        return 'customer_code';
    }

    protected function businessCodePrefix(): string
    {
        return (string) config('identification.master.prefixes.customer');
    }

    public function user()
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function orders()
    {
        return $this->hasMany(Order::class, 'customer_id');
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
