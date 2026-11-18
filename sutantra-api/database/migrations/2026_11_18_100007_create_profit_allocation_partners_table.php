<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Frozen per-partner share used by a profit allocation. The percentage is a
 * snapshot of the effective rule at allocation time, so later rule changes can
 * never rewrite a historical split. The distribution ledger row is linked once
 * finalization posts it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('profit_allocation_partners', function (Blueprint $table) {
            $table->id();
            $table->foreignId('profit_allocation_id')->constrained('profit_allocations')->cascadeOnDelete();
            $table->foreignId('partner_id')->constrained('partners')->restrictOnDelete();
            $table->decimal('share_percentage', 5, 2);
            $table->decimal('allocated_amount', 14, 2);
            $table->foreignId('distribution_transaction_id')->nullable()->constrained('finance_transactions')->nullOnDelete();
            $table->timestamps();

            $table->unique(['profit_allocation_id', 'partner_id'], 'pa_partner_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('profit_allocation_partners');
    }
};
