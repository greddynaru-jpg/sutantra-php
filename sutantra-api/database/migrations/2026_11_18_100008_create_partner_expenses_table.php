<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Additive partner-expense records.
 *
 * This table stores the business detail and approval state only. The cash
 * movement is posted exactly once through the existing finance ledger when
 * reimbursement proceeds, using the ledger's existing polymorphic reference
 * columns. No existing table is altered.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('partner_expenses', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('partner_id')->constrained('partners')->restrictOnDelete();
            $table->foreignId('account_id')->nullable()->constrained('finance_accounts')->nullOnDelete();
            $table->decimal('amount', 14, 2);
            $table->date('expense_date');
            $table->string('description', 255);
            $table->string('status', 20)->default('DRAFT');
            $table->string('idempotency_key', 150)->nullable()->unique();
            $table->foreignId('finance_transaction_id')->nullable()->constrained('finance_transactions')->nullOnDelete();
            $table->foreignId('reversal_transaction_id')->nullable()->constrained('finance_transactions')->nullOnDelete();
            $table->string('reversal_reason', 500)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->foreignId('reimbursed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reimbursed_at')->nullable();
            $table->foreignId('reversed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reversed_at')->nullable();
            $table->timestamps();

            $table->index(['partner_id', 'status']);
            $table->index('expense_date');
            $table->index('status');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('partner_expenses');
    }
};
