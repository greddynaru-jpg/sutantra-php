<?php

namespace App\Services;

use App\Models\BulkOrder;
use App\Services\Finance\Money;
use App\Services\Identification\BulkOrderInvoiceNumberService;
use App\Support\IndianFormat;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Builds the canonical invoice payload for a single Bulk Order and owns the
 * one-time invoice-number assignment.
 *
 * Numbers are assigned lazily and stored on `bulk_orders.invoice_number`, so
 * previewing or downloading an invoice never creates a duplicate record and a
 * given bulk order keeps the same invoice number forever.
 */
final class BulkOrderInvoiceService
{
    public function __construct(
        private readonly BulkOrderInvoiceNumberService $numbers
    ) {
    }

    public function ensureInvoiceNumber(BulkOrder $order): BulkOrder
    {
        if ($this->hasInvoice($order)) {
            return $order;
        }

        return DB::transaction(function () use ($order): BulkOrder {
            $fresh = BulkOrder::query()
                ->whereKey($order->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if ($this->hasInvoice($fresh)) {
                return $fresh;
            }

            // The central generator checks for an existing number, while the
            // unique index on invoice_number is the final concurrency guard.
            // Retry the rare cross-order random collision instead of exposing
            // a database error to the admin.
            for ($attempt = 0; $attempt < 5; $attempt++) {
                $fresh->invoice_number = $this->numbers->next();
                $fresh->invoice_generated_at = now();

                try {
                    $fresh->save();

                    return $fresh->fresh();
                } catch (QueryException $exception) {
                    if (! $this->isDuplicateKey($exception)) {
                        throw $exception;
                    }
                }
            }

            throw new RuntimeException('Unable to assign a unique bulk order invoice number.');
        });
    }

    /**
     * @return array<string,mixed>
     */
    public function payload(BulkOrder $order): array
    {
        $itemTotal = $order->item_total;
        $delivery = Money::format($order->delivery_charges);
        $grandTotal = $order->grand_total;

        $addressLines = $this->addressLines($order->address);

        return [
            'invoiceNumber' => (string) $order->invoice_number,
            'invoiceDate' => IndianFormat::date($order->invoice_generated_at ?? now()),
            'orderDate' => IndianFormat::date($order->date),
            'seller' => [
                'name' => (string) ($order->company_name ?: BulkOrder::SELLER_NAME),
                'address' => (string) ($order->seller_address ?? ''),
                'addressLines' => $this->addressLines($order->seller_address),
                'phone' => (string) ($order->seller_phone ?? ''),
                'fssai' => (string) ($order->fssai_registration ?: BulkOrder::SELLER_FSSAI),
                'udyam' => (string) ($order->udyam_registration ?: BulkOrder::SELLER_UDYAM),
            ],
            'billTo' => [
                'company' => (string) ($order->company ?: BulkOrder::DEFAULT_COMPANY),
                'address' => (string) ($order->address ?? ''),
                'addressLines' => $addressLines,
            ],
            'items' => [
                [
                    'serial' => 1,
                    'description' => (string) $order->item_description,
                    'quantity' => $this->quantity($order->qty),
                    'rate' => IndianFormat::currency($order->price),
                    'amount' => IndianFormat::currency($itemTotal),
                ],
            ],
            'summary' => [
                'subtotal' => IndianFormat::currency($itemTotal),
                'deliveryCharges' => IndianFormat::currency($delivery),
                'grandTotal' => IndianFormat::currency($grandTotal),
            ],
            'raw' => [
                'qty' => (float) $order->qty,
                'price' => (float) $order->price,
                'itemTotal' => (float) $itemTotal,
                'deliveryCharges' => (float) $delivery,
                'grandTotal' => (float) $grandTotal,
            ],
        ];
    }

    private function hasInvoice(BulkOrder $order): bool
    {
        return $order->invoice_number !== null && $order->invoice_number !== '';
    }

    private function isDuplicateKey(QueryException $exception): bool
    {
        return (string) ($exception->errorInfo[0] ?? '') === '23000'
            || (int) ($exception->errorInfo[1] ?? 0) === 1062;
    }

    /**
     * @return list<string>
     */
    private function addressLines(?string $address): array
    {
        if ($address === null || trim($address) === '') {
            return [];
        }

        $lines = preg_split('/\r\n|\r|\n/', $address) ?: [];

        return array_values(array_filter(array_map(
            static fn (string $line): string => trim($line),
            $lines
        ), static fn (string $line): bool => $line !== ''));
    }

    private function quantity(string|float|int|null $value): string
    {
        $formatted = number_format((float) $value, 2, '.', '');

        return rtrim(rtrim($formatted, '0'), '.');
    }
}
