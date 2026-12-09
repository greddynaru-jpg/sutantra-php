<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Adds the seller address to the existing bulk_orders table.
 *
 * This is the only schema change required to persist editable seller details
 * per order. The seller name, FSSAI and Udyam numbers already have columns
 * (`company_name`, `fssai_registration`, `udyam_registration`).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('bulk_orders') && ! Schema::hasColumn('bulk_orders', 'seller_address')) {
            Schema::table('bulk_orders', function (Blueprint $table): void {
                $table->text('seller_address')->nullable()->after('company_name');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('bulk_orders') && Schema::hasColumn('bulk_orders', 'seller_address')) {
            Schema::table('bulk_orders', function (Blueprint $table): void {
                $table->dropColumn('seller_address');
            });
        }
    }
};
