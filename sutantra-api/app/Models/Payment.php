<?php

namespace App\Models;

use App\Models\Concerns\HasTransactionNumber;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Payment extends Model
{
    use HasFactory;
    use HasTransactionNumber;

    public const STATUS_PENDING = 'PENDING';
    public const STATUS_PAID = 'PAID';
    public const STATUS_FAILED = 'FAILED';
    public const STATUS_REFUNDED = 'REFUNDED';

    protected $fillable = [
        'order_id', 'payment_number', 'gateway', 'payment_method', 'payment_reference',
        'gateway_order_id', 'gateway_payment_id', 'amount', 'currency',
        'status', 'payment_status', 'provider_reference',
    ];

    protected function casts(): array
    {
        return ['amount' => 'decimal:2'];
    }

    protected function transactionNumberColumn(): string
    {
        return 'payment_number';
    }

    protected function transactionNumberType(): string
    {
        return 'payment';
    }

    public function order()
    {
        return $this->belongsTo(Order::class, 'order_id');
    }

    public function refunds()
    {
        return $this->hasMany(OrderRefund::class, 'payment_id');
    }
}