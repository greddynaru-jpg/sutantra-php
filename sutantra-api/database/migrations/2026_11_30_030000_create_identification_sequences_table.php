<?php

use App\Services\Identification\MasterCodeService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Creates the single atomic sequence table used by all master codes, then
 * preserves existing valid codes and safely fills missing ones. No existing
 * identifier is overwritten.
 */
return new class extends Migration
{
    private const TABLE = 'identification_sequences';

    /**
     * @var array<int,array{0:string,1:string,2:string,3:string}>
     */
    private const MASTER_COLUMNS = [
        ['customers', 'customer_code', 'customer', 'generateCustomerCode'],
        ['employees', 'employee_code', 'employee', 'generateEmployeeCode'],
        ['partners', 'partner_code', 'partner', 'generatePartnerCode'],
    ];

    public function up(): void
    {
        if (! Schema::hasTable(self::TABLE)) {
            Schema::create(self::TABLE, static function (Blueprint $table): void {
                $table->id();
                $table->string('prefix', 10)->unique();
                $table->unsignedBigInteger('next_value')->default(1);
                $table->timestamps();
            });
        }

        $service = app(MasterCodeService::class);

        // Prime each sequence from existing valid codes before generating any
        // replacements, so an old code can never be issued again.
        $this->observeExistingCodes($service);
        $this->primeSequencesFromAutoIncrement($service);
        $this->fillMissingCodes($service);
    }

    public function down(): void
    {
        Schema::dropIfExists(self::TABLE);
    }

    private function observeExistingCodes(MasterCodeService $service): void
    {
        foreach (self::MASTER_COLUMNS as [$table, $column, $type]) {
            if (! Schema::hasTable($table) || ! Schema::hasColumn($table, $column)) {
                continue;
            }

            $prefix = (string) config("identification.master.prefixes.{$type}");

            DB::table($table)
                ->select(['id', $column])
                ->orderBy('id')
                ->chunkById(200, static function ($rows) use ($service, $table, $column, $prefix): void {
                    foreach ($rows as $row) {
                        if (! blank($row->{$column})) {
                            $service->observeIssuedCode($prefix, (string) $row->{$column});
                        }
                    }
                });
        }
    }

    /**
     * Legacy codes were derived from primary keys. The table auto-increment
     * still records the highest key ever used, so it is used to avoid reissuing
     * a code that belonged to a deleted row.
     */
    private function primeSequencesFromAutoIncrement(MasterCodeService $service): void
    {
        foreach (self::MASTER_COLUMNS as [$table, , $type]) {
            if (! Schema::hasTable($table)) {
                continue;
            }

            $status = DB::selectOne(
                'select AUTO_INCREMENT as auto_increment from information_schema.TABLES '
                .'where TABLE_SCHEMA = database() and TABLE_NAME = ?',
                [$table]
            );
            $nextValue = (int) ($status->auto_increment ?? 1);

            if ($nextValue > 1) {
                $service->advanceSequenceTo(
                    (string) config("identification.master.prefixes.{$type}"),
                    $nextValue
                );
            }
        }
    }

    private function fillMissingCodes(MasterCodeService $service): void
    {
        foreach (self::MASTER_COLUMNS as [$table, $column, $type, $generator]) {
            if (! Schema::hasTable($table) || ! Schema::hasColumn($table, $column)) {
                continue;
            }

            DB::table($table)
                ->select(['id', $column])
                ->orderBy('id')
                ->chunkById(200, static function ($rows) use ($service, $table, $column, $generator): void {
                    foreach ($rows as $row) {
                        if (blank($row->{$column})) {
                            DB::table($table)
                                ->where('id', $row->id)
                                ->update([$column => $service->{$generator}()]);
                        }
                    }
                });
        }
    }
};
