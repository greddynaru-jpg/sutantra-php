<?php

namespace App\Models\Concerns;

use App\Services\Identification\MasterCodeService;

/**
 * Assigns an immutable, human-readable business code after the row is created.
 *
 * Generation is delegated to MasterCodeService, which reserves numbers from a
 * single atomic sequence table. Explicit valid codes are preserved but still
 * advance the sequence so a previously issued number is never reused.
 */
trait HasBusinessCode
{
    public static function bootHasBusinessCode(): void
    {
        static::created(function ($model): void {
            $column = $model->businessCodeColumn();
            $prefix = (string) $model->businessCodePrefix();
            $codes = app(MasterCodeService::class);
            $current = $model->getAttribute($column);

            if (blank($current)) {
                $model->forceFill([
                    $column => $codes->generateForPrefix($prefix),
                ])->saveQuietly();

                return;
            }

            $codes->observeIssuedCode($prefix, (string) $current);
        });
    }

    abstract protected function businessCodeColumn(): string;

    abstract protected function businessCodePrefix(): string;
}
