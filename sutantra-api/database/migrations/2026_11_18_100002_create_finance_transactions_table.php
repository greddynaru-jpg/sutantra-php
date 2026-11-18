<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Double-entry style cash ledger for partner and business money movement.
 *
 * `amount` is always positive. `direction` records whether the business cash
 * position increases (DEBIT) or decreases (CREDIT). Reversals are stored as
 * compensating rows linked through `reversal_of_id`; the original row is never
 * deleted, so the audit trail remains intact.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('finance_transactions', function (Blueprint $table) {
            $table->id();
            $table->string('transaction_number', 40)->unique();
            $table->foreignId('account_id')->constrained('finance_accounts')->restrictOnDelete();
            $table->foreignId('partner_id')->nullable()->constrained('partners')->nullOnDelete();
            $table->string('category', 40);
            $table->string('direction', 10);
            $table->decimal('amount', 14, 2);
            $table->date('transaction_date');
            $table->string('description', 255);
            $table->string('reference_type', 60)->nullable();
            $table->unsignedBigInteger('reference_id')->nullable();
            $table->string('payment_method', 40)->nullable();
            $table->string('status', 20)->default('POSTED');
            $table->foreignId('reversal_of_id')->nullable()->constrained('finance_transactions')->nullOnDelete();
            $table->string('reversal_reason', 500)->nullable();
            // Stored namespaced by actor id, so two admins can safely reuse the
            // same client-generated key without colliding.
            $table->string('idempotency_key', 150)->nullable()->unique();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['account_id', 'transaction_date']);
            $table->index(['partner_id', 'category']);
            $table->index(['status', 'category']);
            $table->index(['reference_type', 'reference_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('finance_transactions');
    }
};
