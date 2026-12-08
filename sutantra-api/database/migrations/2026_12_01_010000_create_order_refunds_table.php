<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Order refunds are recorded separately from the original customer payment.
 *
 * A PENDING refund is only an internal reservation against the refundable
 * balance. A COMPLETED refund permanently reduces the balance; FAILED and
 * CANCELLED rows release their reservation. This table is the sole source of
 * truth for refunds and never creates or updates finance_transactions rows.
 *
 * The nullable finance_transaction_id column is retained only so historical
 * rows written by the former integration remain readable; new refunds leave it
 * empty and no refund lifecycle action writes to it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('order_refunds', function (Blueprint $table) {
            $table->id();
            $table->string('refund_number', 50)->unique();
            $table->foreignId('order_id')->constrained('orders')->restrictOnDelete();
            $table->foreignId('payment_id')->constrained('payments')->restrictOnDelete();
            $table->date('refund_date');
            $table->decimal('amount', 14, 2);
            $table->string('currency', 10)->default('INR');
            $table->string('refund_method', 40);
            $table->string('reference', 100)->nullable();
            $table->string('reason', 40);
            $table->text('notes')->nullable();
            $table->string('status', 20)->default('PENDING');
            $table->string('status_reason', 500)->nullable();
            $table->foreignId('finance_transaction_id')->nullable()
                ->constrained('finance_transactions')->nullOnDelete();
            $table->boolean('is_test')->default(false);
            $table->string('idempotency_key', 150)->nullable()->unique();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('completed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();

            $table->index(['order_id', 'status']);
            $table->index(['payment_id', 'status']);
            $table->index(['status', 'refund_date']);
            $table->index('refund_method');
            $table->index('is_test');
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('order_refunds');
    }
};
