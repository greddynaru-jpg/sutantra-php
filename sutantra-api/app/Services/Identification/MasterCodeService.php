<?php

namespace App\Services\Identification;

use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Centralized sequential code generator for master data.
 *
 * A single table stores one atomic counter per prefix. The counter row is
 * locked for update while a code is issued, so simultaneous creations cannot
 * receive the same number. The unique index on each business-code column
 * remains the final database-level guard.
 */
final class MasterCodeService
{
    private const SEQUENCE_TABLE = 'identification_sequences';

    public function generateCustomerCode(): string
    {
        return $this->generate('customer');
    }

    public function generateEmployeeCode(): string
    {
        return $this->generate('employee');
    }

    public function generatePartnerCode(): string
    {
        return $this->generate('partner');
    }

    /**
     * Generate a code for a configured master prefix.
     *
     * This lets the shared model hook stay generic without hardcoding prefixes
     * in each model or controller.
     */
    public function generateForPrefix(string $prefix): string
    {
        $type = array_search($prefix, $this->prefixes(), true);

        if (! is_string($type)) {
            throw new RuntimeException("Unknown master identification prefix [{$prefix}].");
        }

        return $this->generate($type);
    }

    /**
     * Keep the sequence ahead of a valid code that already exists on a row.
     * This prevents a later generated code from reusing an issued number.
     */
    public function observeIssuedCode(string $prefix, string $code): void
    {
        $length = $this->masterLength();
        $pattern = '/^'.preg_quote($prefix, '/').'-(\d{'.$length.'})$/';

        if (preg_match($pattern, $code, $matches) !== 1) {
            return;
        }

        $this->advanceSequenceTo($prefix, (int) $matches[1] + 1);
    }

    /**
     * Move a sequence forward without issuing a code. Used to preserve codes
     * that were previously issued to rows that no longer exist.
     */
    public function advanceSequenceTo(string $prefix, int $nextValue): void
    {
        if ($nextValue <= 1) {
            return;
        }

        DB::transaction(function () use ($prefix, $nextValue): void {
            $row = $this->sequenceRow($prefix);

            if ($nextValue > (int) $row->next_value) {
                DB::table(self::SEQUENCE_TABLE)
                    ->where('id', $row->id)
                    ->update([
                        'next_value' => $nextValue,
                        'updated_at' => now(),
                    ]);
            }
        });
    }

    private function generate(string $type): string
    {
        return DB::transaction(function () use ($type): string {
            $prefix = (string) config("identification.master.prefixes.{$type}");
            $length = $this->masterLength();
            $row = $this->sequenceRow($prefix);
            $value = (int) $row->next_value;
            $maximum = (10 ** $length) - 1;

            if ($value > $maximum) {
                throw new RuntimeException("The {$prefix} sequence is exhausted.");
            }

            $code = $prefix.'-'.str_pad((string) $value, $length, '0', STR_PAD_LEFT);

            DB::table(self::SEQUENCE_TABLE)
                ->where('id', $row->id)
                ->update([
                    'next_value' => $value + 1,
                    'updated_at' => now(),
                ]);

            return $code;
        });
    }

    private function sequenceRow(string $prefix): object
    {
        DB::table(self::SEQUENCE_TABLE)->insertOrIgnore([
            'prefix' => $prefix,
            'next_value' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $row = DB::table(self::SEQUENCE_TABLE)
            ->where('prefix', $prefix)
            ->lockForUpdate()
            ->first();

        if ($row === null) {
            throw new RuntimeException("Unable to reserve the {$prefix} identification sequence.");
        }

        return $row;
    }

    /**
     * @return array<string,string>
     */
    private function prefixes(): array
    {
        /** @var array<string,string> $prefixes */
        $prefixes = config('identification.master.prefixes', []);

        return $prefixes;
    }

    private function masterLength(): int
    {
        return max(1, (int) config('identification.master.length', 6));
    }
}
