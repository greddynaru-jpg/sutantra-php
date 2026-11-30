<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * TEMPORARY testing controls for the Partner Expenses workflow.
 *
 * Everything added here is isolated and reversible so it can be removed before
 * production release. Test-created expenses and their ledger rows are tagged
 * with is_test; reporting queries exclude them so test activity never changes
 * production balances or reports.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('partner_expenses', function (Blueprint $table): void {
            if (! Schema::hasColumn('partner_expenses', 'is_test')) {
                $table->boolean('is_test')->default(false)->after('posting_status');
            }
            if (! Schema::hasColumn('partner_expenses', 'approval_mode')) {
                $table->string('approval_mode', 40)->nullable()->after('is_test');
            }
            $table->index(['is_test', 'status'], 'pe_test_status_idx');
        });

        Schema::table('finance_transactions', function (Blueprint $table): void {
            if (! Schema::hasColumn('finance_transactions', 'is_test')) {
                $table->boolean('is_test')->default(false)->after('is_journal');
            }
            $table->index(['is_test', 'status'], 'ft_test_status_idx');
        });

        if (! Schema::hasTable('finance_testing_settings')) {
            Schema::create('finance_testing_settings', function (Blueprint $table): void {
                $table->id();
                $table->enum('environment', ['TESTING', 'PRODUCTION'])->default('PRODUCTION');
                $table->boolean('whatsapp_enabled')->default(true);
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('finance_testing_settings');

        Schema::table('finance_transactions', function (Blueprint $table): void {
            $table->dropIndex('ft_test_status_idx');
            $table->dropColumn('is_test');
        });

        Schema::table('partner_expenses', function (Blueprint $table): void {
            $table->dropIndex('pe_test_status_idx');
            $table->dropColumn(['is_test', 'approval_mode']);
        });
    }
};
