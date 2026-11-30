<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Adds a stable, human-readable partner code without changing any existing
 * partner column. Existing partners are backfilled from their primary key,
 * which is already unique; the unique index protects future assignments.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('partners', function (Blueprint $table) {
            $table->string('partner_code', 20)->nullable()->unique()->after('id');
        });

        DB::table('partners')
            ->select('id')
            ->orderBy('id')
            ->get()
            ->each(function (object $partner): void {
                DB::table('partners')->where('id', $partner->id)->update([
                    'partner_code' => 'PTN-'.str_pad((string) $partner->id, 6, '0', STR_PAD_LEFT),
                ]);
            });
    }

    public function down(): void
    {
        Schema::table('partners', function (Blueprint $table) {
            $table->dropUnique(['partner_code']);
            $table->dropColumn('partner_code');
        });
    }
};
