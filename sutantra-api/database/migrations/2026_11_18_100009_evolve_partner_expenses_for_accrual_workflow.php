<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Evolve partner expenses into an accrual-lite workflow.
 *
 * - Approval recognizes the business expense and creates partner payable with no
 *   cash movement. Pending/rejected expenses stay out of finalized totals.
 * - Settlements are recorded separately (partner_expense_settlements) and post
 *   their own cash ledger rows. Their amounts are the authoritative source for
 *   settled/outstanding totals, so no cached settled_amount column is added.
 * - Approval history and settlement history are retained additively.
 *
 * Historical rows and legacy statuses (DRAFT, REIMBURSED, REVERSED) are kept
 * exactly as stored. Application code treats DRAFT as pending approval and
 * REIMBURSED as fully settled, so historical data remains readable without a
 * destructive status rewrite.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('partner_expenses', function (Blueprint $table): void {
            if (! Schema::hasColumn('partner_expenses', 'expense_category')) {
                $table->string('expense_category', 100)->nullable()->after('partner_id');
            }
            if (! Schema::hasColumn('partner_expenses', 'payment_mode')) {
                $table->string('payment_mode', 30)->nullable()->after('expense_category');
            }
            if (! Schema::hasColumn('partner_expenses', 'vendor_name')) {
                $table->string('vendor_name', 150)->nullable()->after('description');
            }
            if (! Schema::hasColumn('partner_expenses', 'reference')) {
                $table->string('reference', 100)->nullable()->after('vendor_name');
            }
            if (! Schema::hasColumn('partner_expenses', 'bill_attachment_path')) {
                $table->string('bill_attachment_path', 500)->nullable()->after('reference');
            }
            if (! Schema::hasColumn('partner_expenses', 'notes')) {
                $table->text('notes')->nullable()->after('bill_attachment_path');
            }
            if (! Schema::hasColumn('partner_expenses', 'rejection_reason')) {
                $table->text('rejection_reason')->nullable()->after('status');
            }
            if (! Schema::hasColumn('partner_expenses', 'submitted_by')) {
                $table->foreignId('submitted_by')->nullable()->after('created_by')->constrained('users')->nullOnDelete();
            }
            if (! Schema::hasColumn('partner_expenses', 'submitted_at')) {
                $table->timestamp('submitted_at')->nullable()->after('submitted_by');
            }
            if (! Schema::hasColumn('partner_expenses', 'rejected_by')) {
                $table->foreignId('rejected_by')->nullable()->after('approved_at')->constrained('users')->nullOnDelete();
            }
            if (! Schema::hasColumn('partner_expenses', 'rejected_at')) {
                $table->timestamp('rejected_at')->nullable()->after('rejected_by');
            }
            if (! Schema::hasColumn('partner_expenses', 'cancelled_by')) {
                $table->foreignId('cancelled_by')->nullable()->after('reversed_at')->constrained('users')->nullOnDelete();
            }
            if (! Schema::hasColumn('partner_expenses', 'cancelled_at')) {
                $table->timestamp('cancelled_at')->nullable()->after('cancelled_by');
            }
        });

        if (! Schema::hasTable('partner_expense_actions')) {
            Schema::create('partner_expense_actions', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('partner_expense_id')->constrained('partner_expenses')->cascadeOnDelete();
                $table->string('action', 30);
                $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
                $table->foreignId('actor_partner_id')->nullable()->constrained('partners')->nullOnDelete();
                $table->string('from_status', 30)->nullable();
                $table->string('to_status', 30)->nullable();
                $table->text('reason')->nullable();
                $table->json('meta')->nullable();
                $table->timestamp('created_at')->useCurrent();
                $table->index(['partner_expense_id', 'id']);
            });
        }

        if (! Schema::hasTable('partner_expense_settlements')) {
            Schema::create('partner_expense_settlements', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('partner_expense_id')->constrained('partner_expenses')->restrictOnDelete();
                $table->foreignId('partner_id')->constrained('partners')->restrictOnDelete();
                $table->foreignId('account_id')->constrained('finance_accounts')->restrictOnDelete();
                $table->decimal('amount', 14, 2);
                $table->date('settlement_date');
                $table->string('idempotency_key', 150)->nullable();
                $table->text('notes')->nullable();
                $table->foreignId('finance_transaction_id')->nullable()->constrained('finance_transactions')->nullOnDelete();
                $table->foreignId('reversal_transaction_id')->nullable()->constrained('finance_transactions')->nullOnDelete();
                $table->text('reversal_reason')->nullable();
                $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $table->foreignId('reversed_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('reversed_at')->nullable();
                $table->timestamps();
                $table->index(['partner_expense_id', 'created_at']);
                $table->index(['partner_id', 'settlement_date']);
                $table->unique(['partner_expense_id', 'idempotency_key'], 'pes_expense_idempotency_unique');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('partner_expense_settlements');
        Schema::dropIfExists('partner_expense_actions');

        Schema::table('partner_expenses', function (Blueprint $table): void {
            $drops = [];
            foreach ([
                'expense_category', 'payment_mode', 'vendor_name', 'reference',
                'bill_attachment_path', 'notes', 'rejection_reason',
                'submitted_by', 'submitted_at', 'rejected_by', 'rejected_at',
                'cancelled_by', 'cancelled_at',
            ] as $column) {
                if (Schema::hasColumn('partner_expenses', $column)) {
                    $drops[] = $column;
                }
            }
            // Dropping constrained columns in SQLite/local dev can be brittle; keep
            // down() best-effort simple. In practice this migration is additive.
            if ($drops !== []) {
                try { $table->dropColumn($drops); } catch (\Throwable) {}
            }
        });
    }
};
