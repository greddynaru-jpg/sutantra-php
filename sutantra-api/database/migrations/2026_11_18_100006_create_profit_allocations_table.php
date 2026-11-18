<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Closed-period profit allocation snapshot.
 *
 * The figures are computed by the service from authoritative records (paid
 * orders and the posted finance ledger) and frozen here at creation time. A
 * finalized allocation posts one PROFIT_DISTRIBUTION ledger row per partner;
 * reversing it posts compensating rows. No original row is ever overwritten.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('profit_allocations', function (Blueprint $table) {
            $table->id();
            $table->string('allocation_number', 40)->unique();
            $table->date('period_start');
            $table->date('period_end');
            $table->decimal('recognized_revenue', 14, 2);
            $table->decimal('recorded_operating_expenses', 14, 2);
            $table->decimal('operating_profit', 14, 2);
            $table->string('rule_key', 60);
            $table->string('status', 20)->default('DRAFT');
            $table->foreignId('distribution_account_id')->nullable()->constrained('finance_accounts')->nullOnDelete();
            $table->text('notes')->nullable();
            // Optional link to the allocation this record corrects. A reversal
            // frees the period; the replacement allocation can point back here.
            $table->foreignId('reversal_of_id')->nullable()->constrained('profit_allocations')->nullOnDelete();
            $table->string('reversal_reason', 500)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('finalized_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('finalized_at')->nullable();
            $table->foreignId('reversed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reversed_at')->nullable();
            $table->timestamps();

            $table->index(['period_start', 'period_end']);
            $table->index('status');
            $table->index('rule_key');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('profit_allocations');
    }
};
