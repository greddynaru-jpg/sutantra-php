<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Customer business identity, independent of login credentials.
 *
 * user_id is nullable so a customer can be managed without a login account.
 * It is unique so one login can own at most one customer profile, while still
 * allowing that same user to hold an employee and/or partner profile.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('customers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->unique()->constrained('users')->nullOnDelete();
            $table->string('customer_code', 20)->nullable()->unique();
            $table->string('name', 150);
            $table->string('phone', 20)->nullable();
            $table->string('email', 150)->nullable();
            $table->string('status', 20)->default('ACTIVE');

            $table->string('billing_name', 150)->nullable();
            $table->string('billing_phone', 20)->nullable();
            $table->string('billing_email', 150)->nullable();
            $table->string('billing_address', 500)->nullable();
            $table->string('billing_city', 100)->nullable();
            $table->string('billing_state', 100)->nullable();
            $table->string('billing_pincode', 10)->nullable();

            $table->boolean('delivery_same_as_billing')->default(true);
            $table->string('delivery_name', 150)->nullable();
            $table->string('delivery_phone', 20)->nullable();
            $table->string('delivery_address', 500)->nullable();
            $table->string('delivery_city', 100)->nullable();
            $table->string('delivery_state', 100)->nullable();
            $table->string('delivery_pincode', 10)->nullable();

            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['status', 'name']);
            $table->index('phone');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('customers');
    }
};
