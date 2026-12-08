<?php

use App\Services\Identification\TransactionNumberService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Ensures the partner transaction tables required by the PTR/PTP number
 * sequences exist and can store their identifiers.
 *
 * The three partner transaction tables already exist in some deployed
 * schemas, so creation is guarded. On those databases this migration only
 * adds the missing payment_number column and backfills it through the
 * centralized TransactionNumberService. Fresh databases get the full schema.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('partner_transaction_types')) {
            Schema::create('partner_transaction_types', function (Blueprint $table): void {
                $table->id();
                $table->string('code', 30)->unique();
                $table->string('name', 100);
                $table->enum('direction', ['IN', 'OUT']);
                $table->boolean('is_active')->default(true);
                $table->timestamps();
            });
        }

        // Reference rows are part of the module contract. They are inserted
        // idempotently so fresh databases and existing deployments converge on
        // the same three active workflows.
        $now = now();
        foreach ([
            ['code' => 'CONTRIBUTION', 'name' => 'Partner Contribution', 'direction' => 'IN'],
            ['code' => 'WITHDRAWAL', 'name' => 'Partner Withdrawal', 'direction' => 'OUT'],
            ['code' => 'REIMBURSEMENT', 'name' => 'Partner Reimbursement', 'direction' => 'OUT'],
        ] as $type) {
            $exists = DB::table('partner_transaction_types')->where('code', $type['code'])->exists();

            if ($exists) {
                DB::table('partner_transaction_types')
                    ->where('code', $type['code'])
                    ->update([
                        'name' => $type['name'],
                        'direction' => $type['direction'],
                        'is_active' => true,
                        'updated_at' => $now,
                    ]);

                continue;
            }

            DB::table('partner_transaction_types')->insert([
                'code' => $type['code'],
                'name' => $type['name'],
                'direction' => $type['direction'],
                'is_active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        if (! Schema::hasTable('partner_transactions')) {
            Schema::create('partner_transactions', function (Blueprint $table): void {
                $table->id();
                $table->string('transaction_number', 50)->unique();
                $table->foreignId('partner_id')->constrained('partners');
                $table->foreignId('transaction_type_id')->constrained('partner_transaction_types');
                $table->foreignId('expense_id')->nullable()->constrained('expenses');
                $table->date('transaction_date');
                $table->decimal('amount', 12, 2);
                $table->string('description', 255)->nullable();
                $table->string('status', 20)->default('PENDING');
                $table->foreignId('created_by')->nullable();
                $table->timestamps();

                $table->index('partner_id', 'idx_partner_id');
                $table->index('transaction_type_id', 'idx_transaction_type_id');
                $table->index('transaction_date', 'idx_transaction_date');
                $table->index('status', 'idx_status');
            });
        }

        $addPaymentNumber = false;

        if (! Schema::hasTable('partner_transaction_payments')) {
            Schema::create('partner_transaction_payments', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('partner_transaction_id')->constrained('partner_transactions');
                $table->string('payment_number', 50)
                    ->unique('uq_partner_transaction_payments_payment_number');
                $table->date('payment_date');
                $table->decimal('amount', 12, 2);
                $table->string('payment_method', 40);
                $table->foreignId('account_id')->nullable();
                $table->string('transaction_reference', 100)->nullable();
                $table->foreignId('created_by')->nullable();
                $table->timestamps();

                $table->index('partner_transaction_id', 'idx_partner_transaction_id');
                $table->index('payment_date', 'idx_payment_date');
            });
        } elseif (! Schema::hasColumn('partner_transaction_payments', 'payment_number')) {
            Schema::table('partner_transaction_payments', function (Blueprint $table): void {
                $table->string('payment_number', 50)
                    ->nullable()
                    ->unique('uq_partner_transaction_payments_payment_number');
            });

            $addPaymentNumber = true;
        }

        if ($addPaymentNumber) {
            $service = app(TransactionNumberService::class);

            DB::table('partner_transaction_payments')
                ->select(['id', 'payment_number'])
                ->orderBy('id')
                ->chunkById(200, static function ($rows) use ($service): void {
                    foreach ($rows as $row) {
                        if (blank($row->payment_number)) {
                            DB::table('partner_transaction_payments')
                                ->where('id', $row->id)
                                ->update([
                                    'payment_number' => $service->generatePartnerTransactionPaymentNumber(),
                                ]);
                        }
                    }
                });

            Schema::table('partner_transaction_payments', function (Blueprint $table): void {
                $table->string('payment_number', 50)->nullable(false)->change();
            });
        }
    }

    public function down(): void
    {
        // Only remove the column added by this migration. The partner
        // transaction tables may predate this application and must not be
        // dropped on rollback.
        if (Schema::hasTable('partner_transaction_payments')
            && Schema::hasColumn('partner_transaction_payments', 'payment_number')) {
            Schema::table('partner_transaction_payments', function (Blueprint $table): void {
                $table->dropUnique('uq_partner_transaction_payments_payment_number');
                $table->dropColumn('payment_number');
            });
        }
    }
};
