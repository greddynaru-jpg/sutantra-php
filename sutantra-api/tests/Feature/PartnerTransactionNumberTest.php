<?php

namespace Tests\Feature;

use App\Models\Partner;
use App\Models\PartnerTransaction;
use App\Models\PartnerTransactionPayment;
use App\Models\PartnerTransactionType;
use App\Services\Identification\TransactionNumberService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Verifies that partner transaction identifiers are allocated by the
 * centralized TransactionNumberService without changing existing sequences.
 */
class PartnerTransactionNumberTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_partner_transaction_and_payment_numbers_follow_approved_formats(): void
    {
        // 2026-12-02 10:55:30 IST (Asia/Kolkata) is 05:25:30 UTC.
        Carbon::setTestNow(Carbon::parse('2026-12-02 05:25:30', 'UTC'));

        $numbers = app(TransactionNumberService::class);

        $this->assertSame('PTR-', config('identification.transactions.prefixes.partner_transaction'));
        $this->assertSame('PTP-', config('identification.transactions.prefixes.partner_transaction_payment'));

        $this->assertMatchesRegularExpression(
            '/^PTR-261202105530-[A-Z0-9]{4}$/',
            $numbers->generatePartnerTransactionNumber()
        );
        $this->assertMatchesRegularExpression(
            '/^PTP-261202105530-[A-Z0-9]{4}$/',
            $numbers->generatePartnerTransactionPaymentNumber()
        );
    }

    public function test_partner_transaction_records_use_ptr_and_ptp_numbers(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-02 05:25:30', 'UTC'));

        $partner = Partner::create(['name' => 'Numbering Test Partner']);
        $type = PartnerTransactionType::updateOrCreate(
            ['code' => 'CONTRIBUTION'],
            [
                'name' => 'Partner Contribution',
                'direction' => 'IN',
                'is_active' => true,
            ]
        );

        $transaction = PartnerTransaction::create([
            'partner_id' => $partner->id,
            'transaction_type_id' => $type->id,
            'transaction_date' => '2026-12-02',
            'amount' => 10000,
            'description' => 'Partner contribution',
        ]);

        $this->assertMatchesRegularExpression(
            '/^PTR-261202105530-[A-Z0-9]{4}$/',
            $transaction->transaction_number
        );
        $this->assertDatabaseHas('partner_transactions', [
            'id' => $transaction->id,
            'transaction_number' => $transaction->transaction_number,
        ]);

        $payment = PartnerTransactionPayment::create([
            'partner_transaction_id' => $transaction->id,
            'payment_date' => '2026-12-02',
            'amount' => 5000,
            'payment_method' => 'CASH',
        ]);

        $this->assertMatchesRegularExpression(
            '/^PTP-261202105530-[A-Z0-9]{4}$/',
            $payment->payment_number
        );
        $this->assertDatabaseHas('partner_transaction_payments', [
            'id' => $payment->id,
            'payment_number' => $payment->payment_number,
        ]);

        $numbers = app(TransactionNumberService::class);
        $this->assertTrue($numbers->isNumberUsed('partner_transaction', $transaction->transaction_number));
        $this->assertTrue($numbers->isNumberUsed('partner_transaction_payment', $payment->payment_number));
    }

    public function test_repeated_generation_produces_unique_numbers(): void
    {
        $numbers = app(TransactionNumberService::class);

        $transactionNumbers = [];
        $paymentNumbers = [];

        for ($i = 0; $i < 50; $i++) {
            $transactionNumbers[] = $numbers->generatePartnerTransactionNumber();
            $paymentNumbers[] = $numbers->generatePartnerTransactionPaymentNumber();
        }

        $this->assertCount(50, array_unique($transactionNumbers));
        $this->assertCount(50, array_unique($paymentNumbers));
    }

    public function test_existing_partner_transaction_number_is_preserved_on_update(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-02 05:25:30', 'UTC'));

        $partner = Partner::create(['name' => 'Immutable Number Partner']);
        $type = PartnerTransactionType::updateOrCreate(
            ['code' => 'WITHDRAWAL'],
            [
                'name' => 'Partner Withdrawal',
                'direction' => 'OUT',
                'is_active' => true,
            ]
        );

        $transaction = PartnerTransaction::create([
            'partner_id' => $partner->id,
            'transaction_type_id' => $type->id,
            'transaction_date' => '2026-12-02',
            'amount' => 2500,
        ]);

        $original = $transaction->transaction_number;
        $transaction->update(['amount' => 3000]);

        $this->assertSame($original, $transaction->fresh()->transaction_number);
    }

    public function test_existing_transaction_prefixes_are_unchanged(): void
    {
        // 2026-11-30 10:15:30 IST is 04:45:30 UTC.
        Carbon::setTestNow(Carbon::parse('2026-11-30 04:45:30', 'UTC'));

        $numbers = app(TransactionNumberService::class);

        $this->assertMatchesRegularExpression('/^ORD-261130101530[A-Z0-9]{4}$/', $numbers->generateOrderNumber());
        $this->assertMatchesRegularExpression('/^EXP-261130101530[A-Z0-9]{4}$/', $numbers->generateExpenseNumber());
        $this->assertMatchesRegularExpression('/^PAY-261130101530[A-Z0-9]{4}$/', $numbers->generatePaymentNumber());
        $this->assertMatchesRegularExpression('/^REF-261130101530-[A-Z0-9]{4}$/', $numbers->generateRefundNumber());
    }
}
