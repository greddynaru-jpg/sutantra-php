<?php

use App\Services\Identification\TransactionNumberService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Adds payment numbers to both payment tables, backfills existing rows before
 * applying NOT NULL, and keeps the two PAY sequences globally unique.
 */
return new class extends Migration
{
    /**
     * @var array<int,array{0:string,1:string}>
     */
    private const TABLES = [
        ['payments', 'uq_payments_payment_number'],
        ['expense_payments', 'uq_expense_payments_payment_number'],
    ];

    public function up(): void
    {
        foreach (self::TABLES as [$table, $index]) {
            if (! Schema::hasTable($table)) {
                continue;
            }

            if (! Schema::hasColumn($table, 'payment_number')) {
                Schema::table($table, static function (Blueprint $blueprint) use ($index): void {
                    $blueprint->string('payment_number', 50)->nullable()->unique($index);
                });
            }
        }

        $service = app(TransactionNumberService::class);

        foreach (self::TABLES as [$table, $index]) {
            if (! Schema::hasTable($table) || ! Schema::hasColumn($table, 'payment_number')) {
                continue;
            }

            DB::table($table)
                ->select(['id', 'payment_number'])
                ->orderBy('id')
                ->chunkById(200, static function ($rows) use ($service, $table): void {
                    foreach ($rows as $row) {
                        if (blank($row->payment_number)) {
                            DB::table($table)
                                ->where('id', $row->id)
                                ->update(['payment_number' => $service->generatePaymentNumber()]);
                        }
                    }
                });

            Schema::table($table, static function (Blueprint $blueprint): void {
                $blueprint->string('payment_number', 50)->nullable(false)->change();
            });
        }
    }

    public function down(): void
    {
        foreach (self::TABLES as [$table, $index]) {
            if (! Schema::hasTable($table) || ! Schema::hasColumn($table, 'payment_number')) {
                continue;
            }

            Schema::table($table, static function (Blueprint $blueprint) use ($index): void {
                try {
                    $blueprint->dropUnique($index);
                } catch (\Throwable) {
                    // The index is removed with the column on platforms where
                    // the explicit drop is unnecessary.
                }

                $blueprint->dropColumn('payment_number');
            });
        }
    }
};
