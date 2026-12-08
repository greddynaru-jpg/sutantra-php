<?php

namespace App\Models;

use App\Models\Concerns\HasTransactionNumber;
use App\Models\Scopes\ExcludeTestFinanceTransactions;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A refund recorded against a successful customer payment.
 *
 * The original order and payment stay untouched. This row carries the full
 * refund workflow: PENDING reserves the amount, COMPLETED finalises the refund
 * record, and FAILED/CANCELLED release the reservation. No lifecycle action
 * writes to finance_transactions; order_refunds is the sole source of truth.
 */
class OrderRefund extends Model
{
    use HasFactory;
    use HasTransactionNumber;

    public const STATUS_PENDING = 'PENDING';
    public const STATUS_COMPLETED = 'COMPLETED';
    public const STATUS_FAILED = 'FAILED';
    public const STATUS_CANCELLED = 'CANCELLED';

    public const STATUSES = [
        self::STATUS_PENDING,
        self::STATUS_COMPLETED,
        self::STATUS_FAILED,
        self::STATUS_CANCELLED,
    ];

    public const ORIGINAL_PAYMENT_METHOD = 'ORIGINAL_PAYMENT_METHOD';
    public const BANK_TRANSFER = 'BANK_TRANSFER';
    public const CASH = 'CASH';

    public const METHODS = [
        self::ORIGINAL_PAYMENT_METHOD,
        self::BANK_TRANSFER,
        self::CASH,
    ];

    public const METHOD_LABELS = [
        self::ORIGINAL_PAYMENT_METHOD => 'Original Payment Method',
        self::BANK_TRANSFER => 'Bank Transfer',
        self::CASH => 'Cash',
    ];

    public const ORDER_CANCELLED = 'ORDER_CANCELLED';
    public const CUSTOMER_REQUEST = 'CUSTOMER_REQUEST';
    public const PRODUCT_UNAVAILABLE = 'PRODUCT_UNAVAILABLE';
    public const OTHER = 'OTHER';

    public const REASONS = [
        self::ORDER_CANCELLED,
        self::CUSTOMER_REQUEST,
        self::PRODUCT_UNAVAILABLE,
        self::OTHER,
    ];

    public const REASON_LABELS = [
        self::ORDER_CANCELLED => 'Order Cancelled',
        self::CUSTOMER_REQUEST => 'Customer Request',
        self::PRODUCT_UNAVAILABLE => 'Product Unavailable',
        self::OTHER => 'Other',
    ];

    protected $fillable = [
        'refund_number',
        'order_id',
        'payment_id',
        'refund_date',
        'amount',
        'currency',
        'refund_method',
        'reference',
        'reason',
        'notes',
        'status',
        'status_reason',
        // Legacy read-only link for historical rows; never written by refunds.
        'finance_transaction_id',
        'is_test',
        'idempotency_key',
        'created_by',
        'completed_by',
        'completed_at',
    ];

    protected function casts(): array
    {
        return [
            'refund_date' => 'date',
            'amount' => 'decimal:2',
            'is_test' => 'boolean',
            'completed_at' => 'datetime',
        ];
    }

    protected function transactionNumberColumn(): string
    {
        return 'refund_number';
    }

    protected function transactionNumberType(): string
    {
        return 'refund';
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class, 'order_id');
    }

    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class, 'payment_id');
    }

    /**
     * Legacy read-only link for historical rows created before order_refunds
     * became the sole source of truth. Refund lifecycle code never writes or
     * loads this relationship.
     */
    public function financeTransaction(): BelongsTo
    {
        return $this->belongsTo(FinanceTransaction::class, 'finance_transaction_id')
            ->withoutGlobalScope(ExcludeTestFinanceTransactions::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function completer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'completed_by');
    }
}
