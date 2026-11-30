<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Link approved partner expenses to balanced accounting entries.
 *
 * The existing finance ledger is a single-row cash ledger. This migration
 * evolves it additively rather than creating a second ledger/GL table:
 *
 * - journal_group_id ties the two balanced legs together;
 * - posting_key gives database-level idempotency per expense and leg;
 * - ledger_account/counter_account carry the debit and credit account names;
 * - is_cash_effect separates non-cash accruals from real bank movements so
 *   existing cash balances and cash-based reports stay correct.
 *
 * partner_expenses gains a funding source (default PARTNER for historical
 * rows) and posting state so approval and accounting remain separate but
 * linked operations.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('partner_expenses', function (Blueprint $table): void {
            if (! Schema::hasColumn('partner_expenses', 'funded_by')) {
                $table->string('funded_by', 20)->default('PARTNER')->after('payment_mode');
            }
            if (! Schema::hasColumn('partner_expenses', 'posting_status')) {
                $table->string('posting_status', 20)->default('PENDING')->after('status');
            }
            if (! Schema::hasColumn('partner_expenses', 'posting_error')) {
                $table->text('posting_error')->nullable()->after('posting_status');
            }
            if (! Schema::hasColumn('partner_expenses', 'posting_group_id')) {
                $table->string('posting_group_id', 40)->nullable()->after('posting_error');
            }
            if (! Schema::hasColumn('partner_expenses', 'posted_at')) {
                $table->timestamp('posted_at')->nullable()->after('posting_group_id');
            }

            $table->index(['posting_status', 'funded_by'], 'pe_posting_status_funded_idx');
        });

        Schema::table('finance_transactions', function (Blueprint $table): void {
            // Journal-only rows can have no cash/bank account (for example,
            // partner-paid expenses). Regular transactions still require one.
            $table->dropForeign(['account_id']);
            $table->unsignedBigInteger('account_id')->nullable()->change();
            // Preserve the original RESTRICT delete behavior. Nullability is
            // only for non-cash journal legs; real cash rows still cannot lose
            // their account silently.
            $table->foreign('account_id')
                ->references('id')
                ->on('finance_accounts')
                ->restrictOnDelete();

            $table->string('posting_key', 150)->nullable()->unique('ft_posting_key_unique');
            $table->string('journal_group_id', 40)->nullable()->after('reference_id');
            $table->string('journal_role', 10)->nullable()->after('journal_group_id');
            $table->string('ledger_account', 150)->nullable()->after('journal_role');
            $table->string('counter_account', 150)->nullable()->after('ledger_account');
            $table->string('source_reference', 100)->nullable()->after('counter_account');
            $table->boolean('is_cash_effect')->default(true)->after('source_reference');
            $table->boolean('is_journal')->default(false)->after('is_cash_effect');

            $table->index(['journal_group_id', 'journal_role'], 'ft_journal_group_role_idx');
            $table->index(['is_cash_effect', 'status'], 'ft_cash_effect_status_idx');
        });
    }

    public function down(): void
    {
        Schema::table('finance_transactions', function (Blueprint $table): void {
            $table->dropIndex('ft_journal_group_role_idx');
            $table->dropIndex('ft_cash_effect_status_idx');
            $table->dropUnique('ft_posting_key_unique');
            $table->dropColumn([
                'posting_key', 'journal_group_id', 'journal_role', 'ledger_account',
                'counter_account', 'source_reference', 'is_cash_effect', 'is_journal',
            ]);

            $table->dropForeign(['account_id']);
            $table->unsignedBigInteger('account_id')->nullable(false)->change();
            $table->foreign('account_id')
                ->references('id')
                ->on('finance_accounts')
                ->restrictOnDelete();
        });

        Schema::table('partner_expenses', function (Blueprint $table): void {
            $table->dropIndex('pe_posting_status_funded_idx');
            $table->dropColumn([
                'funded_by', 'posting_status', 'posting_error',
                'posting_group_id', 'posted_at',
            ]);
        });
    }
};
