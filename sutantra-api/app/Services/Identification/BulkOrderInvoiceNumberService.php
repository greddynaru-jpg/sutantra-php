<?php

namespace App\Services\Identification;

use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Isolated invoice-number generator for Bulk Orders.
 *
 * Reuses the existing generic `identification_sequences` counter table (one
 * row per prefix) without modifying the shared MasterCodeService /
 * TransactionNumberService. The row is locked while a number is issued, so
 * concurrent invoice generations cannot receive the same number. The unique
 * index on `bulk_orders.invoice_number` is the final guard.
 */
final class BulkOrderInvoiceNumberService
{
    private const SEQUENCE_TABLE = 'identification_sequences';

    private const PREFIX = 'BULKINV';

    public function next(): string
    {
        return DB::transaction(function (): string {
            DB::table(self::SEQUENCE_TABLE)->insertOrIgnore([
                'prefix' => self::PREFIX,
                'next_value' => 1,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $row = DB::table(self::SEQUENCE_TABLE)
                ->where('prefix', self::PREFIX)
                ->lockForUpdate()
                ->first();

            if ($row === null) {
                throw new RuntimeException('Unable to reserve the bulk invoice identification sequence.');
            }

            $value = (int) $row->next_value;

            DB::table(self::SEQUENCE_TABLE)
                ->where('id', $row->id)
                ->update([
                    'next_value' => $value + 1,
                    'updated_at' => now(),
                ]);

            return self::PREFIX.'-'.str_pad((string) $value, 4, '0', STR_PAD_LEFT);
        });
    }
}
