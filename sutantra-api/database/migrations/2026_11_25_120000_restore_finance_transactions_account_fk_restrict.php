<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Keep the nullable account_id introduced for non-cash journal legs, but
 * restore the original RESTRICT delete behavior on finance_accounts. Cash and
 * bank rows must never silently lose their account when master data is deleted.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('finance_transactions', function (Blueprint $table): void {
            $table->dropForeign(['account_id']);
            $table->foreign('account_id')
                ->references('id')
                ->on('finance_accounts')
                ->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('finance_transactions', function (Blueprint $table): void {
            $table->dropForeign(['account_id']);
            $table->foreign('account_id')
                ->references('id')
                ->on('finance_accounts')
                ->nullOnDelete();
        });
    }
};
