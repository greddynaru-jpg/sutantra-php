<?php

namespace App\Models;

use App\Models\Concerns\HasTransactionNumber;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Order extends Model
{
    use HasFactory;
    use HasTransactionNumber;

    public const STATUS_CREATED = 'CREATED';
    public const STATUS_CONFIRMED = 'CONFIRMED';
    public const STATUS_SHIPPED = 'SHIPPED';
    public const STATUS_DELIVERED = 'DELIVERED';
    public const STATUS_CANCELLED = 'CANCELLED';

    public const PAYMENT_PENDING = 'PENDING';
    public const PAYMENT_PAID = 'PAID';
    public const PAYMENT_FAILED = 'FAILED';
    public const PAYMENT_REFUNDED = 'REFUNDED';

    protected $fillable = [
        'order_number', 'user_id', 'customer_id', 'status', 'payment_status',
        'subtotal', 'discount_amount', 'delivery_charge', 'tax_amount', 'total_amount',
        'currency', 'customer_name', 'customer_phone', 'customer_email', 'delivery_address',
    ];

    protected function casts(): array
    {
        return [
            'subtotal' => 'decimal:2',
            'discount_amount' => 'decimal:2',
            'delivery_charge' => 'decimal:2',
            'tax_amount' => 'decimal:2',
            'total_amount' => 'decimal:2',
        ];
    }

    protected function transactionNumberColumn(): string
    {
        return 'order_number';
    }

    protected function transactionNumberType(): string
    {
        return 'order';
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function customer()
    {
        return $this->belongsTo(Customer::class, 'customer_id');
    }

    public function items()
    {
        return $this->hasMany(OrderItem::class, 'order_id');
    }

    public function payments()
    {
        return $this->hasMany(Payment::class, 'order_id');
    }

    public function refunds()
    {
        return $this->hasMany(OrderRefund::class, 'order_id');
    }
}