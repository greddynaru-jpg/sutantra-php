<?php

namespace App\Services\Identification;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Centralized timestamp-based number generator for transaction data.
 *
 * Numbers are checked against the relevant database columns before being
 * returned. The unique indexes on those columns are the final guard, and the
 * caller can safely retry generation if a genuine insert-time collision
 * surfaces.
 */
final class TransactionNumberService
{
    private const SUFFIX_ALPHABET = '0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZ';

    public function generateOrderNumber(): string
    {
        return $this->generate('order');
    }

    public function generateExpenseNumber(): string
    {
        return $this->generate('expense');
    }

    public function generatePaymentNumber(): string
    {
        return $this->generate('payment');
    }

    public function generateRefundNumber(): string
    {
        // Refund, partner transaction and partner payment identifiers use a
        // separator before the random suffix. Existing order/expense/payment
        // formats are unchanged.
        return $this->generate('refund', '-');
    }

    public function generatePartnerTransactionNumber(): string
    {
        // Partner transactions use PTR-<timestamp>-<suffix>.
        return $this->generate('partner_transaction', '-');
    }

    public function generatePartnerTransactionPaymentNumber(): string
    {
        // Partner transaction payments use PTP-<timestamp>-<suffix>.
        return $this->generate('partner_transaction_payment', '-');
    }

    public function generateBulkOrderInvoiceNumber(): string
    {
        // Bulk order invoices use BULKORD-<timestamp>-<suffix>, matching the
        // documented prefix and format while leaving all existing document
        // sequences and formats untouched.
        return $this->generate('bulk_order_invoice', '-');
    }

    /**
     * Check whether a candidate number already exists. Payment numbers are
     * validated across both payment tables so PAY identifiers never overlap.
     */
    public function isNumberUsed(string $type, string $number): bool
    {
        return match ($type) {
            'order' => DB::table('orders')->where('order_number', $number)->exists(),
            'expense' => DB::table('expenses')->where('expense_number', $number)->exists(),
            'payment' => DB::table('payments')->where('payment_number', $number)->exists()
                || DB::table('expense_payments')->where('payment_number', $number)->exists(),
            'refund' => DB::table('order_refunds')->where('refund_number', $number)->exists(),
            'partner_transaction' => DB::table('partner_transactions')
                ->where('transaction_number', $number)
                ->exists(),
            'partner_transaction_payment' => DB::table('partner_transaction_payments')
                ->where('payment_number', $number)
                ->exists(),
            'bulk_order_invoice' => DB::table('bulk_orders')
                ->where('invoice_number', $number)
                ->exists(),
            default => throw new RuntimeException("Unknown transaction identification type [{$type}]."),
        };
    }

    private function generate(string $type, string $separator = ''): string
    {
        $prefix = (string) config("identification.transactions.prefixes.{$type}");
        $stamp = Carbon::now($this->timezone())->format($this->timestampFormat());
        $attempts = max(1, (int) config('identification.transactions.generation_attempts', 10));

        for ($attempt = 0; $attempt < $attempts; $attempt++) {
            $number = $prefix.$stamp.$separator.$this->randomSuffix();

            if (! $this->isNumberUsed($type, $number)) {
                return $number;
            }
        }

        throw new RuntimeException("Unable to generate a unique {$prefix} identification number.");
    }

    private function randomSuffix(): string
    {
        $length = max(1, (int) config('identification.transactions.suffix_length', 4));
        $alphabetLength = strlen(self::SUFFIX_ALPHABET);
        $suffix = '';

        for ($i = 0; $i < $length; $i++) {
            $suffix .= self::SUFFIX_ALPHABET[random_int(0, $alphabetLength - 1)];
        }

        return $suffix;
    }

    private function timezone(): string
    {
        return (string) config('identification.transactions.timezone', 'Asia/Kolkata');
    }

    private function timestampFormat(): string
    {
        return (string) config('identification.transactions.timestamp_format', 'ymdHis');
    }
}
