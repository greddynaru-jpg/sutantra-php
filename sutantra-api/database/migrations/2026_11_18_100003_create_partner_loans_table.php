<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Partner loans are tracked separately from expenses. Principal is never
 * treated as an operating cost; repayments are recorded in the ledger with
 * a reference back to the loan.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('partner_loans', function (Blueprint $table) {
            $table->id();
            $table->string('loan_number', 40)->unique();
            $table->foreignId('partner_id')->constrained('partners')->restrictOnDelete();
            $table->foreignId('account_id')->nullable()->constrained('finance_accounts')->nullOnDelete();
            $table->string('direction', 10);
            $table->decimal('principal', 14, 2);
            $table->decimal('interest_rate', 5, 2)->nullable();
            $table->date('started_on');
            $table->date('due_on')->nullable();
            $table->string('status', 20)->default('OPEN');
            $table->string('reference', 100)->nullable();
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['partner_id', 'status']);
            $table->index(['direction', 'started_on']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('partner_loans');
    }
};
