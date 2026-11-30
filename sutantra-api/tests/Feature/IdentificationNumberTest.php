<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\ExpenseCategory;
use App\Models\ExpensePayment;
use App\Models\Order;
use App\Models\Partner;
use App\Models\PartnerExpense;
use App\Models\User;
use App\Services\Identification\MasterCodeService;
use App\Services\Identification\TransactionNumberService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Focused coverage for centralized identification numbers. Other workflow
 * assertions remain in their existing feature suites.
 */
class IdentificationNumberTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_master_sequences_are_independent_and_zero_padded(): void
    {
        $codes = app(MasterCodeService::class);

        $this->assertSame('CUS-000001', $codes->generateCustomerCode());
        $this->assertSame('CUS-000002', $codes->generateCustomerCode());
        $this->assertSame('EMP-000001', $codes->generateEmployeeCode());
        $this->assertSame('EMP-000002', $codes->generateEmployeeCode());
        $this->assertSame('PTN-000001', $codes->generatePartnerCode());
        $this->assertSame('PTN-000002', $codes->generatePartnerCode());
    }

    public function test_generated_master_codes_are_unique_and_never_regenerated_on_update(): void
    {
        $codes = [];

        for ($i = 0; $i < 20; $i++) {
            $customer = Customer::create(['name' => 'Customer '.$i]);
            $codes[] = $customer->customer_code;
        }

        $this->assertCount(20, array_unique($codes));
        $this->assertSame('CUS-000001', $codes[0]);
        $this->assertSame('CUS-000020', $codes[19]);

        $original = $codes[0];
        Customer::findOrFail(Customer::where('customer_code', $original)->value('id'))
            ->update(['name' => 'Renamed customer']);

        $this->assertSame($original, Customer::where('name', 'Renamed customer')->value('customer_code'));
    }

    public function test_existing_valid_master_codes_are_preserved_and_not_reused(): void
    {
        $legacy = Customer::create([
            'name' => 'Legacy customer',
            'customer_code' => 'CUS-000007',
        ]);
        $partner = Partner::create([
            'name' => 'Legacy partner',
            'partner_code' => 'PTN-000009',
        ]);

        $this->assertSame('CUS-000007', $legacy->fresh()->customer_code);
        $this->assertSame('PTN-000009', $partner->fresh()->partner_code);
        $this->assertSame('CUS-000008', app(MasterCodeService::class)->generateCustomerCode());
        $this->assertSame('PTN-000010', app(MasterCodeService::class)->generatePartnerCode());
    }

    public function test_codes_issued_to_deleted_rows_are_not_reused(): void
    {
        $deleted = Customer::create(['name' => 'Customer to delete']);
        $issuedCode = $deleted->customer_code;
        $deleted->delete();

        $nextCode = app(MasterCodeService::class)->generateCustomerCode();

        $this->assertSame('CUS-000001', $issuedCode);
        $this->assertSame('CUS-000002', $nextCode);
        $this->assertNotSame($issuedCode, $nextCode);
    }

    public function test_missing_master_codes_are_backfilled_without_overwriting_valid_codes(): void
    {
        $missingCustomerId = DB::table('customers')->insertGetId([
            'name' => 'Legacy customer without code',
            'status' => Customer::STATUS_ACTIVE,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $missingPartnerId = DB::table('partners')->insertGetId([
            'name' => 'Legacy partner without code',
            'status' => Partner::STATUS_ACTIVE,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $existing = Customer::create([
            'name' => 'Existing coded customer',
            'customer_code' => 'CUS-000004',
        ]);

        $migration = require database_path('migrations/2026_11_30_030000_create_identification_sequences_table.php');
        $migration->up();

        $this->assertSame('CUS-000004', $existing->fresh()->customer_code);
        $this->assertMatchesRegularExpression('/^CUS-\d{6}$/', (string) Customer::findOrFail($missingCustomerId)->customer_code);
        $this->assertMatchesRegularExpression('/^PTN-\d{6}$/', (string) Partner::findOrFail($missingPartnerId)->partner_code);
        $this->assertSame('CUS-000006', app(MasterCodeService::class)->generateCustomerCode());
    }

    public function test_transaction_numbers_follow_the_approved_formats_and_ist_timestamp(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-11-30 06:15:30', 'UTC'));

        $numbers = app(TransactionNumberService::class);

        $this->assertMatchesRegularExpression('/^ORD-261130114530[A-Z0-9]{4}$/', $numbers->generateOrderNumber());
        $this->assertMatchesRegularExpression('/^EXP-261130114530[A-Z0-9]{4}$/', $numbers->generateExpenseNumber());
        $this->assertMatchesRegularExpression('/^PAY-261130114530[A-Z0-9]{4}$/', $numbers->generatePaymentNumber());
    }

    public function test_existing_transaction_numbers_are_preserved_on_update(): void
    {
        $user = User::factory()->create(['phone' => '9000000001']);
        $order = $this->order($user);
        $original = $order->order_number;

        $order->update(['status' => Order::STATUS_CONFIRMED]);

        $this->assertSame($original, $order->fresh()->order_number);
    }

    public function test_payment_number_uniqueness_is_checked_across_both_payment_tables(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-11-30 06:15:30', 'UTC'));

        $user = User::factory()->create(['phone' => '9000000002']);
        $order = $this->order($user);
        $expense = $this->expense($user);

        DB::table('payments')->insert([
            'order_id' => $order->id,
            'gateway' => 'DUMMY',
            'payment_method' => 'DUMMY',
            'payment_number' => 'PAY-261130114530ZZZZ',
            'amount' => 100,
            'currency' => 'INR',
            'status' => 'PAID',
            'payment_status' => 'PAID',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('expense_payments')->insert([
            'expense_id' => $expense->id,
            'payment_date' => '2026-11-30',
            'amount' => 100,
            'payment_number' => 'PAY-261130114530YYYY',
            'paid_by' => 'PARTNER',
            'partner_id' => $expense->partner_id,
            'status' => 'APPROVED',
            'created_by' => $user->id,
            'posting_status' => 'POSTED',
            'is_test' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $numbers = app(TransactionNumberService::class);

        $this->assertTrue($numbers->isNumberUsed('payment', 'PAY-261130114530ZZZZ'));
        $this->assertTrue($numbers->isNumberUsed('payment', 'PAY-261130114530YYYY'));
        $this->assertFalse($numbers->isNumberUsed('payment', 'PAY-261130114530AAAA'));
    }

    public function test_multiple_expense_payments_receive_different_payment_numbers(): void
    {
        $user = User::factory()->create(['phone' => '9000000003']);
        $expense = $this->expense($user);

        $first = ExpensePayment::create($this->paymentAttributes($expense, $user, '50.00'));
        $second = ExpensePayment::create($this->paymentAttributes($expense, $user, '25.00'));

        $this->assertMatchesRegularExpression('/^PAY-\d{12}[A-Z0-9]{4}$/', (string) $first->payment_number);
        $this->assertMatchesRegularExpression('/^PAY-\d{12}[A-Z0-9]{4}$/', (string) $second->payment_number);
        $this->assertNotSame($first->payment_number, $second->payment_number);
    }

    public function test_missing_payment_numbers_are_backfilled_in_both_payment_tables(): void
    {
        $user = User::factory()->create(['phone' => '9000000004']);
        $order = $this->order($user);
        $expense = $this->expense($user);

        Schema::table('payments', static function ($table): void {
            $table->string('payment_number', 50)->nullable()->change();
        });
        Schema::table('expense_payments', static function ($table): void {
            $table->string('payment_number', 50)->nullable()->change();
        });

        $customerPaymentId = DB::table('payments')->insertGetId([
            'order_id' => $order->id,
            'gateway' => 'DUMMY',
            'payment_method' => 'DUMMY',
            'payment_number' => null,
            'amount' => 100,
            'currency' => 'INR',
            'status' => 'PAID',
            'payment_status' => 'PAID',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $expensePaymentId = DB::table('expense_payments')->insertGetId([
            'expense_id' => $expense->id,
            'payment_date' => '2026-11-30',
            'amount' => 100,
            'payment_number' => null,
            'paid_by' => 'PARTNER',
            'partner_id' => $expense->partner_id,
            'status' => 'APPROVED',
            'created_by' => $user->id,
            'posting_status' => 'POSTED',
            'is_test' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $migration = require database_path('migrations/2026_11_30_030100_add_payment_numbers_to_payment_tables.php');
        $migration->up();

        $customerNumber = DB::table('payments')->where('id', $customerPaymentId)->value('payment_number');
        $expenseNumber = DB::table('expense_payments')->where('id', $expensePaymentId)->value('payment_number');

        $this->assertMatchesRegularExpression('/^PAY-\d{12}[A-Z0-9]{4}$/', (string) $customerNumber);
        $this->assertMatchesRegularExpression('/^PAY-\d{12}[A-Z0-9]{4}$/', (string) $expenseNumber);
        $this->assertNotSame($customerNumber, $expenseNumber);
    }

    private function order(User $user): Order
    {
        return Order::create([
            'order_number' => 'ORD-TEST-'.$user->id,
            'user_id' => $user->id,
            'status' => Order::STATUS_CREATED,
            'payment_status' => Order::PAYMENT_PENDING,
            'subtotal' => 100,
            'discount_amount' => 0,
            'delivery_charge' => 0,
            'tax_amount' => 0,
            'total_amount' => 100,
            'currency' => 'INR',
            'customer_name' => $user->name,
            'customer_phone' => $user->phone,
            'delivery_address' => '12-3, Green Street, Hyderabad',
        ]);
    }

    private function expense(User $actor): PartnerExpense
    {
        $partner = Partner::create([
            'name' => 'Partner '.$actor->id,
            'status' => Partner::STATUS_ACTIVE,
        ]);

        return PartnerExpense::create([
            'expense_type' => 'partner',
            'category_id' => ExpenseCategory::query()->where('expense_type', 'partner')->firstOrFail()->id,
            'partner_id' => $partner->id,
            'expense_date' => '2026-11-30',
            'description' => 'Identification test expense',
            'amount' => '250.00',
            'status' => PartnerExpense::STATUS_APPROVED,
            'created_by' => $actor->id,
            'posting_status' => PartnerExpense::POSTING_POSTED,
            'is_test' => false,
        ]);
    }

    /**
     * @return array<string,mixed>
     */
    private function paymentAttributes(PartnerExpense $expense, User $actor, string $amount): array
    {
        return [
            'expense_id' => $expense->id,
            'payment_date' => '2026-11-30',
            'amount' => $amount,
            'payment_method' => 'UPI',
            'paid_by' => ExpensePayment::PAID_BY_PARTNER,
            'partner_id' => $expense->partner_id,
            'status' => ExpensePayment::STATUS_APPROVED,
            'created_by' => $actor->id,
            'approved_by' => $actor->id,
            'approved_at' => now(),
            'posting_status' => ExpensePayment::POSTING_POSTED,
            'is_test' => false,
        ];
    }
}
