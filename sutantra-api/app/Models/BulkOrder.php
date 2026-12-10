<?php

namespace App\Models;

use App\Services\Finance\Money;
use Illuminate\Database\Eloquent\Model;

/**
 * A manually entered corporate/company bulk order.
 *
 * Bulk orders are completely independent of customer checkout orders. The
 * table already existed before this module; the seller columns carry database
 * defaults so new records are populated automatically, and the seller details
 * remain editable per order.
 */
class BulkOrder extends Model
{
    /** Customer company default used when the field is left empty. */
    public const DEFAULT_COMPANY = 'ENOVIX';

    /** Default seller identity pre-filled for new bulk orders. */
    public const SELLER_NAME = 'LMN HOME FOODS';
    public const SELLER_FSSAI = '23626028000989';
    public const SELLER_UDYAM = 'UDYAM-TS-09-0258019';

    protected $table = 'bulk_orders';

    protected $fillable = [
        'date',
        'company',
        'address',
        'item_description',
        'qty',
        'price',
        'delivery_charges',
        'company_name',
        'seller_address',
        'seller_phone',
        'fssai_registration',
        'udyam_registration',
        'invoice_number',
        'invoice_generated_at',
    ];

    protected $appends = [
        'item_total',
        'grand_total',
    ];

    protected function casts(): array
    {
        return [
            'date' => 'date',
            'qty' => 'decimal:2',
            'price' => 'decimal:2',
            'delivery_charges' => 'decimal:2',
            'invoice_generated_at' => 'datetime',
        ];
    }

    /**
     * Item total = qty × price, calculated in minor units (paise) so the
     * stored/server value is authoritative and free of binary float drift.
     */
    public function getItemTotalAttribute(): string
    {
        return Money::fromMinor($this->itemTotalMinor());
    }

    /**
     * Grand total = item total + delivery charges.
     */
    public function getGrandTotalAttribute(): string
    {
        return Money::add($this->item_total, (string) $this->delivery_charges);
    }

    public function itemTotalMinor(): int
    {
        $minor = (int) round(((float) $this->qty * (float) $this->price) * 100);

        return max(0, $minor);
    }
}
