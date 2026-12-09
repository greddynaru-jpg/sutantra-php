<?php

namespace Tests\Feature;

use App\Models\FinanceAccount;
use App\Models\FinanceAuditLog;
use App\Models\FinanceTransaction;
use App\Models\Order;
use App\Models\OrderRefund;
use App\Models\Partner;
use App\Models\Payment;
use App\Models\User;
use App\Services\Finance\FinanceLedgerService;
use App\Services\Finance\FinanceTestingSettingService;
use App\Services\Finance\OrderRefundService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use ReflectionMethod;
use RuntimeException;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * Order Refunds lifecycle: pending reservations, partial/full refunds,
 * concurrency-safe balance checks and centralized numbering. order_refunds is
 * the sole source of truth; orders, customer payments and finance_transactions
 * are read-only throughout.
 */
class OrderRefundTest extends TestCase
{
    use RefreshDatabase;

    private int $sequence = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->sequence = 0;
    }

    private function superAdmin(): User
    {
        return User::factory()->create(['role' => User::ROLE_SUPER_ADMIN]);
    }

    private function admin(): User
    {
        return User::factory()->create(['role' => User::ROLE_ADMIN]);
    }

    private function account(User $actor): FinanceAccount
    {
        $this->sequence++;

        return FinanceAccount::create([
            'name' => 'Refund Bank '.$this->sequence,
            'type' => FinanceAccount::TYPE_BANK,
            'opening_balance' => '100000.00',
            'currency' => 'INR',
            'is_active' => true,
            'created_by' => $actor->id,
        ]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function order(User $actor, string $customer = 'Refund Customer', array $overrides = []): Order
    {
        $this->sequence++;

        return Order::create(array_merge([
            'user_id' => $actor->id,
            'customer_name' => $customer,
            'customer_phone' => '9'.str_pad((string) (910000000 + $this->sequence), 9, '0', STR_PAD_LEFT),
            'customer_email' => 'refund'.$this->sequence.'@example.test',
            'delivery_address' => 'Test address',
            'status' => Order::STATUS_CANCELLED,
            'payment_status' => Order::PAYMENT_PAID,
            'total_amount' => '1000.00',
            'currency' => 'INR',
        ], $overrides));
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function payment(Order $order, string $amount = '1000.00', array $overrides = []): Payment
    {
        return Payment::create(array_merge([
            'order_id' => $order->id,
            'gateway' => 'DUMMY',
            'payment_method' => 'UPI',
            'payment_reference' => 'PAYREF-'.Str::upper(Str::random(8)),
            'amount' => $amount,
            'currency' => 'INR',
            'status' => Payment::STATUS_PAID,
            'payment_status' => Payment::STATUS_PAID,
        ], $overrides));
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function refundPayload(Order $order, Payment $payment, string $amount, array $overrides = []): array
    {
        $this->sequence++;

        return array_merge([
            'order_id' => $order->id,
            'payment_id' => $payment->id,
            'refund_date' => '2026-12-01',
            'amount' => $amount,
            'refund_method' => OrderRefund::ORIGINAL_PAYMENT_METHOD,
            'reason' => OrderRefund::CUSTOMER_REQUEST,
            'reference' => null,
            'notes' => 'Test refund '.$this->sequence,
            'submission_token' => 'token-'.Str::lower(Str::random(16)),
        ], $overrides);
    }

    private function record(User $actor, array $payload)
    {
        return $this->actingAs($actor, 'sanctum')->postJson(
            '/api/admin/finance/order-refunds',
            $payload
        );
    }

    private function detail(User $actor, int $orderId)
    {
        return $this->actingAs($actor, 'sanctum')->getJson(
            '/api/admin/finance/order-refunds/orders/'.$orderId
        );
    }

    private function complete(User $actor, OrderRefund $refund)
    {
        return $this->actingAs($actor, 'sanctum')->postJson(
            '/api/admin/finance/order-refunds/'.$refund->id.'/complete'
        );
    }

    /**
     * Full row-level snapshots catch inserts, updates and deletes, including
     * timestamps, without relying on the model's test-scope filters.
     *
     * @return array<int, array<string, mixed>>
     */
    private function financeSnapshot(): array
    {
        return DB::table('finance_transactions')
            ->orderBy('id')
            ->get()
            ->map(static fn (\stdClass $row): array => (array) $row)
            ->all();
    }

    private function unrelatedFinanceTransaction(User $actor): FinanceTransaction
    {
        $this->sequence++;

        return FinanceTransaction::create([
            'transaction_number' => 'FT-SENTINEL-'.$this->sequence,
            'account_id' => $this->account($actor)->id,
            'category' => FinanceTransaction::CATEGORY_OPERATING_EXPENSE,
            'direction' => FinanceTransaction::DIRECTION_CREDIT,
            'amount' => '75.00',
            'transaction_date' => '2026-01-15',
            'description' => 'Unrelated sentinel transaction '.$this->sequence,
            'status' => FinanceTransaction::STATUS_POSTED,
            'idempotency_key' => 'sentinel-'.$this->sequence,
            'created_by' => $actor->id,
            'is_test' => false,
        ]);
    }

    private function partner(User $actor): Partner
    {
        $this->sequence++;

        return Partner::create([
            'name' => 'Regression Partner '.$this->sequence,
            'status' => Partner::STATUS_ACTIVE,
            'joined_on' => '2026-01-01',
            'created_by' => $actor->id,
        ]);
    }

    public function test_recording_refund_creates_only_an_order_refund_record(): void
    {
        $actor = $this->superAdmin();
        $sentinel = $this->unrelatedFinanceTransaction($actor);
        $order = $this->order($actor);
        $payment = $this->payment($order);
        $orderBefore = $order->only(['order_number', 'status', 'payment_status', 'total_amount']);
        $paymentBefore = $payment->only(['payment_number', 'status', 'payment_status', 'amount']);
        $financeBefore = $this->financeSnapshot();

        $stored = $this->record($actor, $this->refundPayload($order, $payment, '1000.00'))
            ->assertCreated()
            ->assertJsonPath('data.status', OrderRefund::STATUS_PENDING)
            ->assertJsonPath('data.amount', '1000.00')
            ->assertJsonPath('data.refundMethodLabel', 'Original Payment Method')
            ->assertJsonPath('data.reasonLabel', 'Customer Request')
            ->assertJsonPath('data.canCancel', true)
            ->assertJsonPath('data.canComplete', true);

        $payload = $stored->json('data');
        $this->assertArrayNotHasKey('financeTransactionId', $payload);
        $this->assertArrayNotHasKey('financeTransactionNumber', $payload);

        $number = $payload['refundNumber'];
        $this->assertMatchesRegularExpression('/^REF-\d{12}-[A-Z0-9]{4}$/', $number);
        $this->assertSame(1, FinanceAuditLog::query()->where('action', 'ORDER_REFUND_RECORDED')->count());
        $this->assertSame($financeBefore, $this->financeSnapshot());

        $refund = OrderRefund::query()->findOrFail($payload['id']);
        $this->assertSame($order->id, (int) $refund->order_id);
        $this->assertSame($payment->id, (int) $refund->payment_id);
        $this->assertSame($number, $refund->refund_number);
        $this->assertSame('1000.00', (string) $refund->amount);
        $this->assertSame(OrderRefund::STATUS_PENDING, $refund->status);
        $this->assertNull($refund->finance_transaction_id);

        $this->detail($actor, $order->id)
            ->assertOk()
            ->assertJsonPath('data.remainingRefundable', '1000.00')
            ->assertJsonPath('data.pendingReservations', '1000.00')
            ->assertJsonPath('data.availableForRefund', '0.00');

        $this->assertSame($orderBefore, $order->fresh()->only(array_keys($orderBefore)));
        $this->assertSame($paymentBefore, $payment->fresh()->only(array_keys($paymentBefore)));
        $this->assertSame($sentinel->id, (int) DB::table('finance_transactions')->where('id', $sentinel->id)->value('id'));
    }

    public function test_completing_refund_updates_only_order_refund_and_never_posts_ledger(): void
    {
        $actor = $this->superAdmin();
        $this->unrelatedFinanceTransaction($actor);
        $order = $this->order($actor);
        $payment = $this->payment($order);

        $stored = $this->record($actor, $this->refundPayload($order, $payment, '1000.00'))
            ->assertCreated()
            ->json('data');
        $refund = OrderRefund::query()->findOrFail($stored['id']);
        $financeBefore = $this->financeSnapshot();

        $completed = $this->complete($actor, $refund)
            ->assertOk()
            ->assertJsonPath('data.status', OrderRefund::STATUS_COMPLETED)
            ->assertJsonPath('data.canCancel', false)
            ->assertJsonPath('data.canComplete', false);
        $payload = $completed->json('data');
        $this->assertArrayNotHasKey('financeTransactionId', $payload);
        $this->assertArrayNotHasKey('financeTransactionNumber', $payload);
        $this->assertNotNull($payload['completedAt']);

        $refund->refresh();
        $this->assertSame(OrderRefund::STATUS_COMPLETED, $refund->status);
        $this->assertSame($actor->id, (int) $refund->completed_by);
        $this->assertNotNull($refund->completed_at);
        $this->assertNull($refund->finance_transaction_id);
        $this->assertSame($financeBefore, $this->financeSnapshot());
        $this->assertSame(1, FinanceAuditLog::query()->where('action', 'ORDER_REFUND_COMPLETED')->count());

        $this->complete($actor, $refund)
            ->assertOk()
            ->assertJsonPath('replayed', true);
        $this->assertSame($financeBefore, $this->financeSnapshot());
        $this->assertSame(1, OrderRefund::query()->whereKey($refund->id)->count());

        $this->detail($actor, $order->id)
            ->assertOk()
            ->assertJsonPath('data.remainingRefundable', '0.00')
            ->assertJsonPath('data.completedRefunds', '1000.00')
            ->assertJsonPath('data.availableForRefund', '0.00')
            ->assertJsonPath('data.refundStatus', OrderRefund::STATUS_COMPLETED);
    }

    public function test_valid_partial_refund_and_multiple_partial_refunds_update_balances(): void
    {
        $actor = $this->superAdmin();
        $this->unrelatedFinanceTransaction($actor);
        $order = $this->order($actor);
        $payment = $this->payment($order, '1000.00');
        $financeBefore = $this->financeSnapshot();

        $first = $this->record($actor, $this->refundPayload($order, $payment, '250.00'))
            ->assertCreated()
            ->json('data');
        $this->detail($actor, $order->id)
            ->assertOk()
            ->assertJsonPath('data.remainingRefundable', '1000.00')
            ->assertJsonPath('data.pendingReservations', '250.00')
            ->assertJsonPath('data.availableForRefund', '750.00');

        $this->complete($actor, OrderRefund::findOrFail($first['id']))->assertOk();
        $this->detail($actor, $order->id)
            ->assertOk()
            ->assertJsonPath('data.remainingRefundable', '750.00')
            ->assertJsonPath('data.completedRefunds', '250.00')
            ->assertJsonPath('data.pendingReservations', '0.00')
            ->assertJsonPath('data.availableForRefund', '750.00');

        $second = $this->record($actor, $this->refundPayload($order, $payment, '300.00'))
            ->assertCreated()
            ->json('data');
        $this->complete($actor, OrderRefund::findOrFail($second['id']))->assertOk();
        $this->detail($actor, $order->id)
            ->assertOk()
            ->assertJsonPath('data.remainingRefundable', '450.00')
            ->assertJsonPath('data.completedRefunds', '550.00')
            ->assertJsonPath('data.availableForRefund', '450.00')
            ->assertJsonPath('data.payments.0.remainingRefundable', '450.00');

        $this->assertSame(2, OrderRefund::query()->where('status', OrderRefund::STATUS_COMPLETED)->count());
        $this->assertSame($financeBefore, $this->financeSnapshot());
    }

    public function test_refund_exceeding_remaining_balance_is_rejected(): void
    {
        $actor = $this->superAdmin();
        $this->unrelatedFinanceTransaction($actor);
        $order = $this->order($actor);
        $payment = $this->payment($order, '1000.00');
        $financeBefore = $this->financeSnapshot();
        $first = $this->record($actor, $this->refundPayload($order, $payment, '700.00'))->assertCreated()->json('data');
        $this->complete($actor, OrderRefund::findOrFail($first['id']))->assertOk();

        $this->record($actor, $this->refundPayload($order, $payment, '301.00'))
            ->assertStatus(422)
            ->assertJsonValidationErrors('amount');

        $this->assertSame(1, OrderRefund::query()->count());
        $this->assertSame($financeBefore, $this->financeSnapshot());
    }

    public function test_order_without_successful_payment_is_excluded_and_rejected(): void
    {
        $actor = $this->superAdmin();
        $this->account($actor);
        $order = $this->order($actor, 'Unpaid Customer', ['payment_status' => Order::PAYMENT_PENDING]);
        $payment = $this->payment($order, '1000.00', [
            'status' => Payment::STATUS_PENDING,
            'payment_status' => Payment::STATUS_PENDING,
        ]);

        $this->actingAs($actor, 'sanctum')->getJson('/api/admin/finance/order-refunds/orders')
            ->assertOk()
            ->assertJsonPath('summary.totalEligibleOrders', 0);

        $this->record($actor, $this->refundPayload($order, $payment, '100.00'))
            ->assertStatus(422)
            ->assertJsonValidationErrors('payment_id');
        $this->assertSame(0, OrderRefund::query()->count());
    }

    public function test_payment_must_belong_to_selected_order(): void
    {
        $actor = $this->superAdmin();
        $this->account($actor);
        $orderA = $this->order($actor, 'Order A');
        $orderB = $this->order($actor, 'Order B');
        $paymentB = $this->payment($orderB, '1000.00');

        $this->record($actor, $this->refundPayload($orderA, $paymentB, '100.00'))
            ->assertStatus(422)
            ->assertJsonValidationErrors('payment_id');
        $this->assertSame(0, OrderRefund::query()->count());
    }

    public function test_order_payload_supports_multiple_successful_payments_when_schema_allows(): void
    {
        $actor = $this->superAdmin();
        $order = $this->order($actor, 'Multi Payment Customer');

        $first = (new Payment())->forceFill([
            'id' => 901,
            'order_id' => $order->id,
            'payment_number' => 'PAY-TEST-0001',
            'payment_reference' => 'MULTI-1',
            'payment_method' => 'UPI',
            'gateway' => 'DUMMY',
            'amount' => '400.00',
            'currency' => 'INR',
            'status' => Payment::STATUS_PAID,
            'payment_status' => Payment::STATUS_PAID,
        ]);
        $second = (new Payment())->forceFill([
            'id' => 902,
            'order_id' => $order->id,
            'payment_number' => 'PAY-TEST-0002',
            'payment_reference' => 'MULTI-2',
            'payment_method' => 'CARD',
            'gateway' => 'DUMMY',
            'amount' => '600.00',
            'currency' => 'INR',
            'status' => Payment::STATUS_PAID,
            'payment_status' => Payment::STATUS_PAID,
        ]);

        $order->setRelation('payments', new Collection([$first, $second]));
        $order->setRelation('refunds', new Collection());

        $method = new ReflectionMethod(OrderRefundService::class, 'orderPayload');
        $method->setAccessible(true);
        $payload = $method->invoke(app(OrderRefundService::class), $order);

        $this->assertCount(2, $payload['payments']);
        $this->assertSame('400.00', $payload['payments'][0]['originalAmount']);
        $this->assertSame('600.00', $payload['payments'][1]['originalAmount']);
        $this->assertSame('1000.00', $payload['originalAmount']);
        $this->assertSame('1000.00', $payload['availableForRefund']);
    }

    public function test_duplicate_submission_is_replayed_without_duplicate_refund_or_financial_entry(): void
    {
        $actor = $this->superAdmin();
        $this->unrelatedFinanceTransaction($actor);
        $order = $this->order($actor);
        $payment = $this->payment($order);
        $payload = $this->refundPayload($order, $payment, '250.00');
        $financeBefore = $this->financeSnapshot();

        $first = $this->record($actor, $payload)->assertCreated()->json('data');
        $second = $this->record($actor, $payload)
            ->assertOk()
            ->assertJsonPath('replayed', true)
            ->assertJsonPath('data.refundNumber', $first['refundNumber']);

        $this->assertSame($first['id'], $second['data']['id']);
        $this->assertSame(1, OrderRefund::query()->count());
        $this->assertSame($financeBefore, $this->financeSnapshot());

        $newSubmission = $payload;
        $newSubmission['submission_token'] = 'different-token';
        $third = $this->record($actor, $newSubmission)->assertCreated()->json('data');
        $this->assertNotSame($first['refundNumber'], $third['refundNumber']);
        $this->assertSame(2, OrderRefund::query()->count());
        $this->assertSame($financeBefore, $this->financeSnapshot());
    }

    public function test_sequential_pending_reservations_prevent_over_refund_race(): void
    {
        $actor = $this->superAdmin();
        $this->unrelatedFinanceTransaction($actor);
        $order = $this->order($actor);
        $payment = $this->payment($order, '1000.00');
        $financeBefore = $this->financeSnapshot();

        $this->record($actor, $this->refundPayload($order, $payment, '600.00'))->assertCreated();
        $this->record($actor, $this->refundPayload($order, $payment, '600.00'))
            ->assertStatus(422)
            ->assertJsonValidationErrors('amount');

        $this->assertSame(1, OrderRefund::query()->count());
        $this->assertSame($financeBefore, $this->financeSnapshot());

        DB::table('order_refunds')->update(['status' => OrderRefund::STATUS_FAILED]);
        $this->record($actor, $this->refundPayload($order, $payment, '1000.00'))
            ->assertCreated()
            ->assertJsonPath('data.amount', '1000.00');
    }

    public function test_missing_mandatory_fields_and_invalid_amounts_are_rejected(): void
    {
        $actor = $this->superAdmin();

        $this->record($actor, [])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['order_id', 'payment_id', 'refund_date', 'amount', 'refund_method', 'reason']);

        $order = $this->order($actor);
        $payment = $this->payment($order);

        foreach (['0', '-10.00', '10.123', '10000000000000'] as $amount) {
            $this->record($actor, $this->refundPayload($order, $payment, $amount))
                ->assertStatus(422)
                ->assertJsonValidationErrors('amount');
        }

        $this->record($actor, $this->refundPayload($order, $payment, '100.00', [
            'refund_method' => OrderRefund::BANK_TRANSFER,
            'reference' => null,
        ]))->assertStatus(422)->assertJsonValidationErrors('reference');

        $this->assertSame(0, OrderRefund::query()->count());
    }

    public function test_database_failure_during_save_rolls_back_refund(): void
    {
        $actor = $this->superAdmin();
        $this->unrelatedFinanceTransaction($actor);
        $order = $this->order($actor);
        $payment = $this->payment($order);
        $financeBefore = $this->financeSnapshot();

        OrderRefund::creating(static function (): void {
            throw new RuntimeException('forced database failure');
        });

        $this->record($actor, $this->refundPayload($order, $payment, '250.00'))
            ->assertStatus(500);

        $this->assertSame(0, OrderRefund::query()->count());
        $this->assertSame(0, FinanceAuditLog::query()->count());
        $this->assertSame($financeBefore, $this->financeSnapshot());
    }

    public function test_pending_refund_can_fail_or_be_cancelled_without_financial_entries(): void
    {
        $actor = $this->superAdmin();
        $this->unrelatedFinanceTransaction($actor);
        $order = $this->order($actor);
        $payment = $this->payment($order);
        $financeBefore = $this->financeSnapshot();

        $first = $this->record($actor, $this->refundPayload($order, $payment, '400.00'))->assertCreated()->json('data');
        $this->assertSame(true, $first['canCancel']);
        $this->assertSame(true, $first['canComplete']);
        $this->actingAs($actor, 'sanctum')->postJson(
            '/api/admin/finance/order-refunds/'.$first['id'].'/fail',
            ['reason' => 'Customer withdrew request']
        )->assertOk()
            ->assertJsonPath('data.status', OrderRefund::STATUS_FAILED)
            ->assertJsonPath('data.canCancel', false)
            ->assertJsonPath('data.canComplete', false);

        $second = $this->record($actor, $this->refundPayload($order, $payment, '300.00'))->assertCreated()->json('data');
        $this->actingAs($actor, 'sanctum')->postJson(
            '/api/admin/finance/order-refunds/'.$second['id'].'/cancel',
            ['reason' => 'Duplicate request']
        )->assertOk()
            ->assertJsonPath('data.status', OrderRefund::STATUS_CANCELLED)
            ->assertJsonPath('data.canCancel', false)
            ->assertJsonPath('data.canComplete', false);

        $this->detail($actor, $order->id)
            ->assertOk()
            ->assertJsonPath('data.pendingReservations', '0.00')
            ->assertJsonPath('data.availableForRefund', '1000.00');
        $this->assertSame($financeBefore, $this->financeSnapshot());
        $this->assertNull(OrderRefund::findOrFail($first['id'])->finance_transaction_id);
        $this->assertNull(OrderRefund::findOrFail($second['id'])->finance_transaction_id);
        $this->assertSame(1, FinanceAuditLog::query()->where('action', 'ORDER_REFUND_FAILED')->count());
        $this->assertSame(1, FinanceAuditLog::query()->where('action', 'ORDER_REFUND_CANCELLED')->count());

        $this->actingAs($actor, 'sanctum')->postJson(
            '/api/admin/finance/order-refunds/'.$first['id'].'/complete'
        )->assertStatus(422)->assertJsonValidationErrors('refund');
    }

    public function test_only_super_admin_can_complete_and_completed_refunds_cannot_be_edited_or_deleted(): void
    {
        $admin = $this->admin();
        $super = $this->superAdmin();
        $this->unrelatedFinanceTransaction($super);
        $order = $this->order($admin);
        $payment = $this->payment($order);
        $financeBefore = $this->financeSnapshot();

        $stored = $this->record($admin, $this->refundPayload($order, $payment, '100.00'))
            ->assertCreated()
            ->json('data');
        $refund = OrderRefund::findOrFail($stored['id']);

        $this->complete($admin, $refund)->assertStatus(403);
        $this->complete($super, $refund)->assertOk();

        foreach (['PUT', 'PATCH', 'DELETE'] as $method) {
            $this->actingAs($super, 'sanctum')->json(
                $method,
                '/api/admin/finance/order-refunds/'.$refund->id,
                ['amount' => '1.00']
            )->assertStatus(405);
        }

        $this->assertSame('100.00', OrderRefund::findOrFail($refund->id)->amount);
        $this->assertNull(OrderRefund::findOrFail($refund->id)->finance_transaction_id);
        $this->assertSame($financeBefore, $this->financeSnapshot());
    }

    public function test_concurrent_submissions_serialize_on_payment_and_allow_only_one_reservation(): void
    {
        $actor = $this->superAdmin();
        $account = $this->account($actor);
        $order = $this->order($actor, 'Concurrent Customer');
        $payment = $this->payment($order, '1000.00');
        app(FinanceTestingSettingService::class)->current();

        // RefreshDatabase wraps each test in a transaction. Commit it so the
        // two worker processes can see the fixtures and contend on the same
        // committed payment row; the fixtures are removed and the transaction
        // is restored in finally().
        DB::commit();

        $tempDir = sys_get_temp_dir();
        $worker = $tempDir.DIRECTORY_SEPARATOR.'sutantra-refund-worker-'.Str::lower(Str::random(10)).'.php';
        $payloadFiles = [
            $tempDir.DIRECTORY_SEPARATOR.'sutantra-refund-a-'.Str::lower(Str::random(10)).'.json',
            $tempDir.DIRECTORY_SEPARATOR.'sutantra-refund-b-'.Str::lower(Str::random(10)).'.json',
        ];

        $connection = config('database.connections.mysql');
        $environment = [
            'APP_ENV' => 'testing',
            'DB_CONNECTION' => 'mysql',
            'DB_HOST' => (string) $connection['host'],
            'DB_PORT' => (string) $connection['port'],
            'DB_DATABASE' => (string) $connection['database'],
            'DB_USERNAME' => (string) $connection['username'],
            'DB_PASSWORD' => (string) $connection['password'],
            'DB_URL' => '',
            'CACHE_STORE' => 'array',
        ];

        try {
            file_put_contents($worker, <<<'PHP'
<?php
require $argv[1].'/vendor/autoload.php';
$app = require_once $argv[1].'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$payload = json_decode(file_get_contents($argv[2]), true, 512, JSON_THROW_ON_ERROR);
$actorId = (int) $payload['actor_id'];
unset($payload['actor_id']);
$actor = App\Models\User::findOrFail($actorId);

try {
    $result = app(App\Services\Finance\OrderRefundService::class)->store($payload, $actor);
    echo json_encode(['ok' => true, 'data' => $result['data']], JSON_THROW_ON_ERROR);
} catch (Illuminate\Validation\ValidationException $exception) {
    echo json_encode(['ok' => false, 'errors' => $exception->errors()], JSON_THROW_ON_ERROR);
} catch (Throwable $exception) {
    echo json_encode(['ok' => false, 'error' => $exception->getMessage()], JSON_THROW_ON_ERROR);
}
PHP);

            $processes = [];
            foreach ($payloadFiles as $index => $payloadFile) {
                $payload = $this->refundPayload($order, $payment, '600.00');
                $payload['actor_id'] = $actor->id;
                $payload['notes'] = 'Concurrent worker '.($index + 1);
                file_put_contents($payloadFile, json_encode($payload, JSON_THROW_ON_ERROR));

                $process = new Process(
                    [PHP_BINARY, $worker, base_path(), $payloadFile],
                    base_path(),
                    $environment,
                    null,
                    90
                );
                $processes[] = $process;
                $process->start();
            }

            foreach ($processes as $process) {
                $process->wait();
            }

            $results = array_map(static function (Process $process): array {
                $decoded = json_decode(trim($process->getOutput()), true);

                return is_array($decoded) ? $decoded : ['ok' => false, 'error' => trim($process->getErrorOutput())];
            }, $processes);

            $succeeded = array_values(array_filter($results, static fn (array $result): bool => $result['ok'] === true));
            $rejected = array_values(array_filter($results, static fn (array $result): bool => $result['ok'] === false));

            $this->assertCount(1, $succeeded, json_encode($results, JSON_PRETTY_PRINT));
            $this->assertCount(1, $rejected, json_encode($results, JSON_PRETTY_PRINT));
            $this->assertArrayHasKey('amount', $rejected[0]['errors'] ?? []);
            $this->assertMatchesRegularExpression(
                '/^REF-\d{12}-[A-Z0-9]{4}$/',
                (string) ($succeeded[0]['data']['refundNumber'] ?? '')
            );
            $this->assertSame(1, OrderRefund::query()->where('payment_id', $payment->id)->count());
            $this->assertSame(0, FinanceTransaction::query()->count());
        } finally {
            foreach ($payloadFiles as $payloadFile) {
                @unlink($payloadFile);
            }
            @unlink($worker);

            OrderRefund::query()->where('payment_id', $payment->id)->delete();
            FinanceAuditLog::query()->where('actor_id', $actor->id)->delete();
            Payment::query()->where('id', $payment->id)->delete();
            Order::query()->where('id', $order->id)->delete();
            FinanceAccount::query()->where('id', $account->id)->delete();
            User::query()->where('id', $actor->id)->delete();
            DB::beginTransaction();
        }
    }

    public function test_refund_history_is_served_from_order_refunds_only(): void
    {
        $actor = $this->superAdmin();
        $this->unrelatedFinanceTransaction($actor);
        $order = $this->order($actor, 'History Customer');
        $payment = $this->payment($order);
        $financeBefore = $this->financeSnapshot();

        $completed = $this->record($actor, $this->refundPayload($order, $payment, '125.50'))
            ->assertCreated()
            ->json('data');
        $this->complete($actor, OrderRefund::findOrFail($completed['id']))->assertOk();

        $cancelled = $this->record($actor, $this->refundPayload($order, $payment, '100.00'))
            ->assertCreated()
            ->json('data');
        $this->actingAs($actor, 'sanctum')->postJson(
            '/api/admin/finance/order-refunds/'.$cancelled['id'].'/cancel',
            ['reason' => 'Customer changed their mind']
        )->assertOk();

        $detail = $this->detail($actor, $order->id)
            ->assertOk()
            ->assertJsonPath('data.completedRefunds', '125.50')
            ->assertJsonPath('data.refundStatus', 'PARTIALLY_REFUNDED')
            ->json('data');

        $history = collect($detail['refunds'])->keyBy('refundNumber');
        $this->assertCount(2, $history);
        $this->assertSame(OrderRefund::STATUS_COMPLETED, $history[$completed['refundNumber']]['status']);
        $this->assertSame('125.50', $history[$completed['refundNumber']]['amount']);
        $this->assertSame(OrderRefund::STATUS_CANCELLED, $history[$cancelled['refundNumber']]['status']);
        $this->assertSame('100.00', $history[$cancelled['refundNumber']]['amount']);

        foreach ($history as $row) {
            $this->assertArrayNotHasKey('financeTransactionId', $row);
            $this->assertArrayNotHasKey('financeTransactionNumber', $row);
        }

        $single = $this->actingAs($actor, 'sanctum')
            ->getJson('/api/admin/finance/order-refunds/'.$completed['id'])
            ->assertOk()
            ->assertJsonPath('data.refundNumber', $completed['refundNumber'])
            ->assertJsonPath('data.status', OrderRefund::STATUS_COMPLETED)
            ->json('data');
        $this->assertArrayNotHasKey('financeTransactionId', $single);
        $this->assertArrayNotHasKey('financeTransactionNumber', $single);
        $this->assertSame($financeBefore, $this->financeSnapshot());
    }

    public function test_shared_finance_ledger_still_posts_non_refund_categories(): void
    {
        $actor = $this->superAdmin();
        $account = $this->account($actor);
        $partner = $this->partner($actor);
        $ledger = app(FinanceLedgerService::class);
        $cases = [
            [FinanceTransaction::CATEGORY_OPERATING_EXPENSE, []],
            [FinanceTransaction::CATEGORY_CAPITAL_CONTRIBUTION, ['partner_id' => $partner->id]],
            [FinanceTransaction::CATEGORY_PARTNER_WITHDRAWAL, ['partner_id' => $partner->id]],
            [FinanceTransaction::CATEGORY_PARTNER_REIMBURSEMENT, ['partner_id' => $partner->id]],
            [FinanceTransaction::CATEGORY_PARTNER_EXPENSE_SETTLEMENT, ['partner_id' => $partner->id]],
            [FinanceTransaction::CATEGORY_REVENUE_RECEIPT, []],
        ];

        foreach ($cases as $index => [$category, $extra]) {
            $result = $ledger->createTransaction(array_merge([
                'account_id' => $account->id,
                'category' => $category,
                'amount' => '10.00',
                'transaction_date' => '2026-12-01',
                'description' => 'Regression posting '.$category,
                'idempotency_key' => 'regression-'.$index,
                'is_test' => false,
            ], $extra), $actor, true);

            $this->assertFalse($result['replayed']);
            $this->assertSame($category, $result['transaction']->category);
            $this->assertSame(FinanceTransaction::STATUS_POSTED, $result['transaction']->status);
        }

        $this->assertSame(
            count($cases),
            FinanceTransaction::query()->where('description', 'like', 'Regression posting %')->count()
        );
    }

    public function test_refund_list_filters_return_summary_and_camel_case_payload(): void
    {
        $actor = $this->superAdmin();
        $this->account($actor);
        $order = $this->order($actor, 'List Customer');
        $payment = $this->payment($order);
        $first = $this->record($actor, $this->refundPayload($order, $payment, '125.50'))->assertCreated()->json('data');
        $this->complete($actor, OrderRefund::findOrFail($first['id']))->assertOk();

        $this->actingAs($actor, 'sanctum')->getJson('/api/admin/finance/order-refunds?refund_status=PARTIALLY_REFUNDED&search=LIST')
            ->assertOk()
            ->assertJsonPath('summary.totalEligibleOrders', 1)
            ->assertJsonPath('summary.totalCompletedRefundCount', 1)
            ->assertJsonPath('summary.totalCompletedRefundAmount', '125.50')
            ->assertJsonPath('data.0.orderNumber', $order->order_number)
            ->assertJsonPath('data.0.orderPrice', '1000.00')
            ->assertJsonPath('data.0.eligiblePaidAmount', '1000.00')
            ->assertJsonPath('data.0.refundStatus', 'PARTIALLY_REFUNDED')
            ->assertJsonPath('data.0.refunds.0.refundNumber', $first['refundNumber'])
            ->assertJsonPath('data.0.refunds.0.paymentReference', $payment->payment_reference);
    }

    public function test_cancelled_order_is_required_for_listing_and_recording(): void
    {
        $actor = $this->superAdmin();
        $this->account($actor);
        $order = $this->order($actor, 'Delivered Customer', ['status' => Order::STATUS_DELIVERED]);
        $payment = $this->payment($order);

        $this->actingAs($actor, 'sanctum')->getJson('/api/admin/finance/order-refunds/orders')
            ->assertOk()
            ->assertJsonPath('summary.totalEligibleOrders', 0);

        $this->record($actor, $this->refundPayload($order, $payment, '100.00'))
            ->assertStatus(422)
            ->assertJsonValidationErrors('order_id');
        $this->assertSame(0, OrderRefund::query()->count());
    }

    public function test_delivery_and_additional_charges_are_excluded_from_the_refund_cap(): void
    {
        $actor = $this->superAdmin();
        $this->account($actor);
        $order = $this->order($actor, 'Delivery Customer', [
            'subtotal' => '1000.00',
            'discount_amount' => '0.00',
            'delivery_charge' => '50.00',
            'tax_amount' => '20.00',
            'total_amount' => '1070.00',
        ]);
        $payment = $this->payment($order, '1070.00');

        $this->detail($actor, $order->id)
            ->assertOk()
            ->assertJsonPath('data.orderPrice', '1000.00')
            ->assertJsonPath('data.eligiblePaidAmount', '1000.00')
            ->assertJsonPath('data.availableForRefund', '1000.00');

        $this->record($actor, $this->refundPayload($order, $payment, '1000.01'))
            ->assertStatus(422)
            ->assertJsonValidationErrors('amount');

        $this->record($actor, $this->refundPayload($order, $payment, '1000.00'))
            ->assertCreated()
            ->assertJsonPath('data.amount', '1000.00');
    }

    public function test_historical_cancelled_order_remains_refundable(): void
    {
        $actor = $this->superAdmin();
        $this->account($actor);
        $order = $this->order($actor, 'Historical Customer');
        $order->forceFill(['created_at' => now()->subYears(2)])->save();
        $payment = $this->payment($order);

        $this->actingAs($actor, 'sanctum')->getJson('/api/admin/finance/order-refunds?search=HISTORICAL')
            ->assertOk()
            ->assertJsonPath('summary.totalEligibleOrders', 1)
            ->assertJsonPath('data.0.orderNumber', $order->order_number);

        $this->record($actor, $this->refundPayload($order, $payment, '200.00'))
            ->assertCreated();
    }
}
