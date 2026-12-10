<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Adds the LMN HOME FOODS business phone number to the existing bulk_orders table.
 *
 * Idempotent: safe to run on databases where the column already exists.
 * No other table is touched.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('bulk_orders') && ! Schema::hasColumn('bulk_orders', 'seller_phone')) {
            Schema::table('bulk_orders', function (Blueprint $table): void {
                $table->string('seller_phone', 30)->nullable()->after('seller_address');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('bulk_orders') && Schema::hasColumn('bulk_orders', 'seller_phone')) {
            Schema::table('bulk_orders', function (Blueprint $table): void {
                $table->dropColumn('seller_phone');
            });
        }
    }
};
