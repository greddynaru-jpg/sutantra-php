<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Effective-dated profit share configuration.
 *
 * One row stores one partner's percentage in a rule set identified by
 * `rule_key`. The service validates that all rows sharing a rule_key total
 * 100.00 before the set is committed, so percentages are never hardcoded in
 * application logic.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('profit_share_rules', function (Blueprint $table) {
            $table->id();
            $table->string('rule_key', 60);
            $table->foreignId('partner_id')->constrained('partners')->restrictOnDelete();
            $table->decimal('share_percentage', 5, 2);
            $table->date('effective_from');
            $table->date('effective_to')->nullable();
            $table->boolean('is_active')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['rule_key', 'partner_id']);
            $table->index(['partner_id', 'effective_from', 'effective_to']);
            $table->index(['effective_from', 'effective_to', 'is_active']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('profit_share_rules');
    }
};
