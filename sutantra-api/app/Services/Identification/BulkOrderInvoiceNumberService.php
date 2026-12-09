<?php

namespace App\Services\Identification;

/**
 * Bulk Orders adapter for the centralized transaction-number generator.
 *
 * The shared TransactionNumberService owns the BULKORD timestamp/random format
 * and the uniqueness check against `bulk_orders.invoice_number`. Keeping this
 * small adapter inside the module preserves the existing Bulk Orders service
 * boundary without duplicating numbering logic.
 */
final class BulkOrderInvoiceNumberService
{
    public function __construct(
        private readonly TransactionNumberService $numbers
    ) {
    }

    public function next(): string
    {
        return $this->numbers->generateBulkOrderInvoiceNumber();
    }
}
