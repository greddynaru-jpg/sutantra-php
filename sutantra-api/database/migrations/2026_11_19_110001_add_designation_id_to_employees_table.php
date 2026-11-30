<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    /**
     * Add the master link while keeping the original string as a historical
     * snapshot. Existing employee rows are backfilled from their own values;
     * nothing is rewritten or deleted.
     */
    public function up(): void
    {
        if (! Schema::hasColumn('employees', 'designation_id')) {
            Schema::table('employees', function (Blueprint $table): void {
                $table->foreignId('designation_id')
                    ->nullable()
                    ->after('designation')
                    ->constrained('designations')
                    ->nullOnDelete();

                $table->index('designation_id');
            });
        }

        $names = DB::table('employees')
            ->whereNotNull('designation')
            ->where('designation', '!=', '')
            ->distinct()
            ->orderBy('designation')
            ->pluck('designation');

        foreach ($names as $name) {
            $existing = DB::table('designations')->where('name', $name)->first();

            if ($existing !== null) {
                $designationId = $existing->id;
            } else {
                $base = Str::upper(Str::slug((string) $name, '_'));
                if ($base === '') {
                    $base = 'DESIGNATION';
                }

                $code = $base;
                $suffix = 2;
                while (DB::table('designations')->where('code', $code)->exists()) {
                    $code = $base.'_'.$suffix;
                    $suffix++;
                }

                $designationId = DB::table('designations')->insertGetId([
                    'code' => $code,
                    'name' => $name,
                    'description' => 'Migrated from the employee designation text field.',
                    'is_active' => true,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            DB::table('employees')
                ->where('designation', $name)
                ->whereNull('designation_id')
                ->update(['designation_id' => $designationId]);
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('employees', 'designation_id')) {
            Schema::table('employees', function (Blueprint $table): void {
                $table->dropConstrainedForeignId('designation_id');
            });
        }
    }
};
