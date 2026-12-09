<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Ensures the pre-existing `bulk_orders` table has the columns the Bulk Orders
 * module needs. The table was created out-of-band on the existing installation,
 * so this migration is intentionally idempotent:
 *
 *  - On a fresh (test/CI) schema the table is created with the full shape.
 *  - On the existing production table only the missing columns are added.
 *
 * No other table is touched. The base `bulk_orders` columns and records are
 * preserved exactly as they are.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('bulk_orders')) {
            Schema::create('bulk_orders', function (Blueprint $table) {
                $table->id();
                $table->date('date');
                $table->string('company', 150)->default('ENOVIX');
                $table->text('address')->nullable();
                $table->string('item_description', 255);
                $table->decimal('qty', 12, 2)->default(0);
                $table->decimal('price', 12, 2)->default(0);
                $table->decimal('delivery_charges', 12, 2)->default(0);
                $table->string('company_name', 200)->default('LMN HOME FOODS');
                $table->string('fssai_registration', 100)->default('23626028000989');
                $table->string('udyam_registration', 100)->default('UDYAM-TS-09-0258019');
                $table->string('invoice_number', 40)->nullable()->unique();
                $table->timestamp('invoice_generated_at')->nullable();
                $table->timestamps();
            });

            return;
        }

        Schema::table('bulk_orders', function (Blueprint $table) {
            if (! Schema::hasColumn('bulk_orders', 'address')) {
                $table->text('address')->nullable()->after('company');
            }

            if (! Schema::hasColumn('bulk_orders', 'delivery_charges')) {
                $table->decimal('delivery_charges', 12, 2)->default(0)->after('price');
            }

            if (! Schema::hasColumn('bulk_orders', 'invoice_number')) {
                $table->string('invoice_number', 40)->nullable()->unique()->after('udyam_registration');
            }

            if (! Schema::hasColumn('bulk_orders', 'invoice_generated_at')) {
                $table->timestamp('invoice_generated_at')->nullable()->after('invoice_number');
            }
        });
    }

    public function down(): void
    {
        // The base table may predate this migration, so it is never dropped.
        if (! Schema::hasTable('bulk_orders')) {
            return;
        }

        $indexes = collect(Schema::getIndexes('bulk_orders'))->pluck('name');

        if ($indexes->contains('bulk_orders_invoice_number_unique')) {
            Schema::table('bulk_orders', function (Blueprint $table) {
                $table->dropUnique('bulk_orders_invoice_number_unique');
            });
        }

        Schema::table('bulk_orders', function (Blueprint $table) {
            if (Schema::hasColumn('bulk_orders', 'invoice_generated_at')) {
                $table->dropColumn('invoice_generated_at');
            }

            if (Schema::hasColumn('bulk_orders', 'invoice_number')) {
                $table->dropColumn('invoice_number');
            }

            if (Schema::hasColumn('bulk_orders', 'delivery_charges')) {
                $table->dropColumn('delivery_charges');
            }

            if (Schema::hasColumn('bulk_orders', 'address')) {
                $table->dropColumn('address');
            }
        });
    }
};
