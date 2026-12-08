<?php

namespace App\Models\Concerns;

use App\Services\Identification\TransactionNumberService;

/**
 * Fills a blank transaction identifier immediately before a row is inserted.
 * Explicit identifiers supplied by legacy imports or existing workflows are
 * preserved and are never regenerated on update.
 */
trait HasTransactionNumber
{
    public static function bootHasTransactionNumber(): void
    {
        static::creating(function ($model): void {
            $column = $model->transactionNumberColumn();

            if (! blank($model->getAttribute($column))) {
                return;
            }

            $service = app(TransactionNumberService::class);
            $number = match ($model->transactionNumberType()) {
                'order' => $service->generateOrderNumber(),
                'expense' => $service->generateExpenseNumber(),
                'payment' => $service->generatePaymentNumber(),
                'refund' => $service->generateRefundNumber(),
                'partner_transaction' => $service->generatePartnerTransactionNumber(),
                'partner_transaction_payment' => $service->generatePartnerTransactionPaymentNumber(),
                default => throw new \RuntimeException('Unknown transaction identification type.'),
            };

            $model->forceFill([$column => $number]);
        });
    }

    abstract protected function transactionNumberColumn(): string;

    abstract protected function transactionNumberType(): string;
}
