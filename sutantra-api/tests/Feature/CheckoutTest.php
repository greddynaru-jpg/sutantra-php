<?php

namespace Tests\Feature;

use App\Models\Cart;
use App\Models\CartItem;
use App\Models\Customer;
use App\Models\DeliveryPincode;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use RuntimeException;
use Tests\TestCase;

class CheckoutTest extends TestCase
{
    use RefreshDatabase;

    private const UNSERVICEABLE = 'Delivery is not available for this location.';

    private int $categorySeq = 0;

    private function makeProduct(array $overrides = []): Product
    {
        $this->categorySeq++;
        $category = ProductCategory::create([
            'name' => 'Category ' . $this->categorySeq,
            'active' => true,
        ]);

        return Product::create(array_merge([
            'name' => 'Product ' . uniqid(),
            'category_id' => $category->id,
            'price' => 100.00,
            'unit' => '500 GM',
            'available' => true,
            'stock_quantity' => 10,
        ], $overrides));
    }

    private function fillCart(User $user, array $productsAndQuantities): Cart
    {
        $cart = Cart::create(['user_id' => $user->id, 'status' => Cart::STATUS_ACTIVE]);

        foreach ($productsAndQuantities as [$product, $quantity]) {
            CartItem::create([
                'cart_id' => $cart->id,
                'product_id' => $product->id,
                'quantity' => $quantity,
                'unit_price' => $product->price,
            ]);
        }

        return $cart;
    }

    private function pincode(string $pincode = '500001', float $charge = 40.00, bool $active = true): DeliveryPincode
    {
        return DeliveryPincode::create([
            'pincode' => $pincode,
            'delivery_charge' => $charge,
            'active' => $active,
        ]);
    }

    private function address(array $overrides = []): array
    {
        return array_merge([
            'name' => 'Asha Rao',
            'phone' => '9876543210',
            'address' => '12-3, Green Street',
            'city' => 'Hyderabad',
            'state' => 'Telangana',
            'pincode' => '500001',
        ], $overrides);
    }

    public function test_quote_and_order_require_authentication(): void
    {
        $this->postJson('/api/checkout/quote', ['pincode' => '500001'])->assertUnauthorized();
        $this->postJson('/api/orders', $this->address())->assertUnauthorized();
    }

    public function test_quote_rejects_unserviceable_pincode_with_exact_message(): void
    {
        $user = User::factory()->create();
        $product = $this->makeProduct();
        $this->fillCart($user, [[$product, 1]]);

        $response = $this->actingAs($user, 'sanctum')
            ->postJson('/api/checkout/quote', ['pincode' => '999999'])
            ->assertOk()
            ->assertJsonPath('serviceable', false)
            ->assertJsonPath('message', self::UNSERVICEABLE);

        $this->assertArrayNotHasKey('deliveryCharge', $response->json());
        $this->assertArrayNotHasKey('totalAmount', $response->json());
    }

    public function test_quote_rejects_inactive_pincode(): void
    {
        $user = User::factory()->create();
        $product = $this->makeProduct();
        $this->fillCart($user, [[$product, 1]]);
        $this->pincode('500001', 40.00, false);

        $this->actingAs($user, 'sanctum')
            ->postJson('/api/checkout/quote', ['pincode' => '500001'])
            ->assertOk()
            ->assertJsonPath('serviceable', false)
            ->assertJsonPath('message', self::UNSERVICEABLE);
    }

    public function test_quote_uses_database_prices_and_per_pincode_charge(): void
    {
        $user = User::factory()->create();
        $product = $this->makeProduct(['price' => 130.00]);
        $this->fillCart($user, [[$product, 2]]);
        $this->pincode('500001', 40.00);

        $this->actingAs($user, 'sanctum')
            ->postJson('/api/checkout/quote', [
                'pincode' => '500001',
                // Client-supplied amounts must be ignored.
                'subtotal' => 1,
                'deliveryCharge' => 0,
                'totalAmount' => 1,
                'serviceable' => true,
            ])
            ->assertOk()
            ->assertJsonPath('serviceable', true)
            ->assertJsonPath('subtotal', 260)
            ->assertJsonPath('deliveryCharge', 40)
            ->assertJsonPath('totalAmount', 300)
            ->assertJsonPath('discountAmount', 0)
            ->assertJsonPath('taxAmount', 0)
            ->assertJsonPath('items.0.productId', $product->id)
            ->assertJsonPath('items.0.quantity', 2)
            ->assertJsonPath('items.0.unitPrice', 130)
            ->assertJsonPath('items.0.lineTotal', 260);
    }

    public function test_quote_rejects_invalid_pincode_format(): void
    {
        $user = User::factory()->create();
        $product = $this->makeProduct();
        $this->fillCart($user, [[$product, 1]]);

        $this->actingAs($user, 'sanctum')
            ->postJson('/api/checkout/quote', ['pincode' => '12AB'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('pincode');
    }

    public function test_quote_requires_a_non_empty_cart(): void
    {
        $user = User::factory()->create();
        $this->pincode();

        $this->actingAs($user, 'sanctum')
            ->postJson('/api/checkout/quote', ['pincode' => '500001'])
            ->assertStatus(422)
            ->assertJsonPath('message', 'Your cart is empty.');
    }

    public function test_unavailable_product_blocks_quote_and_order(): void
    {
        $user = User::factory()->create();
        $product = $this->makeProduct(['available' => false]);
        $this->fillCart($user, [[$product, 1]]);
        $this->pincode();

        $this->actingAs($user, 'sanctum')
            ->postJson('/api/checkout/quote', ['pincode' => '500001'])
            ->assertStatus(422);

        $this->actingAs($user, 'sanctum')
            ->postJson('/api/orders', $this->address())
            ->assertStatus(422);

        $this->assertDatabaseCount('orders', 0);
    }

    public function test_insufficient_stock_blocks_order_and_leaves_no_partial_records(): void
    {
        $user = User::factory()->create();
        $product = $this->makeProduct(['stock_quantity' => 1]);
        $this->fillCart($user, [[$product, 2]]);
        $this->pincode();

        $this->actingAs($user, 'sanctum')
            ->postJson('/api/orders', $this->address())
            ->assertStatus(422);

        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseCount('order_items', 0);
    }

    public function test_order_is_created_with_server_totals_and_pending_payment(): void
    {
        $user = User::factory()->create(['email' => 'asha@example.test']);
        $product = $this->makeProduct(['price' => 130.00, 'unit' => '1 KG']);
        $cart = $this->fillCart($user, [[$product, 2]]);
        $this->pincode('500001', 40.00);

        $initialStatus = \App\Models\OrderStatus::query()
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->orderBy('id')
            ->value('code') ?? Order::STATUS_CREATED;

        $response = $this->actingAs($user, 'sanctum')
            ->postJson('/api/orders', $this->address())
            ->assertCreated()
            ->assertJsonPath('data.status', $initialStatus)
            ->assertJsonPath('data.paymentStatus', Order::PAYMENT_PENDING)
            ->assertJsonPath('data.subtotal', 260)
            ->assertJsonPath('data.deliveryCharge', 40)
            ->assertJsonPath('data.totalAmount', 300)
            ->assertJsonPath('data.items.0.productId', $product->id)
            ->assertJsonPath('data.items.0.quantity', 2);

        $orderId = $response->json('data.id');

        $this->assertDatabaseHas('orders', [
            'id' => $orderId,
            'user_id' => $user->id,
            'status' => $initialStatus,
            'payment_status' => Order::PAYMENT_PENDING,
            'subtotal' => 260,
            'delivery_charge' => 40,
            'total_amount' => 300,
            'discount_amount' => 0,
            'tax_amount' => 0,
            'currency' => 'INR',
            'customer_name' => 'Asha Rao',
            'customer_phone' => '9876543210',
            'customer_email' => 'asha@example.test',
        ]);

        $order = Order::findOrFail($orderId);
        $this->assertStringContainsString('12-3, Green Street', $order->delivery_address);
        $this->assertStringContainsString('Hyderabad, Telangana - 500001', $order->delivery_address);
        $this->assertStringContainsString('Phone: 9876543210', $order->delivery_address);

        $this->assertDatabaseHas('order_items', [
            'order_id' => $orderId,
            'product_id' => $product->id,
            'product_name' => $product->name,
            'quantity' => 2,
            'unit_price' => 130,
            'total_price' => 260,
            'unit' => '1 KG',
        ]);

        // Cart is cleared only after the order was created.
        $this->assertDatabaseCount('cart_items', 0);
        $this->assertDatabaseHas('carts', ['id' => $cart->id, 'status' => Cart::STATUS_ACTIVE]);

        // No payment record was fabricated.
        $this->assertDatabaseCount('payments', 0);
    }

    public function test_client_supplied_totals_and_serviceability_are_ignored(): void
    {
        $user = User::factory()->create();
        $product = $this->makeProduct(['price' => 90.00]);
        $this->fillCart($user, [[$product, 2]]);
        $this->pincode('500001', 25.00);

        $this->actingAs($user, 'sanctum')
            ->postJson('/api/orders', $this->address([
                'subtotal' => 1,
                'deliveryCharge' => 0,
                'totalAmount' => 1,
                'serviceable' => true,
            ]))
            ->assertCreated()
            ->assertJsonPath('data.subtotal', 180)
            ->assertJsonPath('data.deliveryCharge', 25)
            ->assertJsonPath('data.totalAmount', 205);

        $this->assertDatabaseHas('orders', [
            'user_id' => $user->id,
            'subtotal' => 180,
            'delivery_charge' => 25,
            'total_amount' => 205,
        ]);
    }

    public function test_unserviceable_pincode_cannot_create_an_order(): void
    {
        $user = User::factory()->create();
        $product = $this->makeProduct();
        $this->fillCart($user, [[$product, 1]]);
        $this->pincode('500001', 40.00, false);

        $this->actingAs($user, 'sanctum')
            ->postJson('/api/orders', $this->address())
            ->assertStatus(422)
            ->assertJsonPath('message', self::UNSERVICEABLE)
            ->assertJsonValidationErrors('pincode');

        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseCount('cart_items', 1);
    }

    public function test_order_requires_all_delivery_details(): void
    {
        $user = User::factory()->create();
        $product = $this->makeProduct();
        $this->fillCart($user, [[$product, 1]]);
        $this->pincode();

        $this->actingAs($user, 'sanctum')
            ->postJson('/api/orders', [])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['name', 'phone', 'address', 'city', 'state', 'pincode']);

        $this->assertDatabaseCount('orders', 0);
    }

    public function test_repeated_submission_does_not_create_a_duplicate_order(): void
    {
        $user = User::factory()->create();
        $product = $this->makeProduct();
        $this->fillCart($user, [[$product, 1]]);
        $this->pincode();

        $this->actingAs($user, 'sanctum')
            ->postJson('/api/orders', $this->address())
            ->assertCreated();

        $this->actingAs($user, 'sanctum')
            ->postJson('/api/orders', $this->address())
            ->assertStatus(422)
            ->assertJsonPath('message', 'Your cart is empty.');

        $this->assertDatabaseCount('orders', 1);
        $this->assertDatabaseCount('order_items', 1);
    }

    public function test_a_customer_cannot_spend_another_customers_cart(): void
    {
        $owner = User::factory()->create();
        $other = User::factory()->create();
        $product = $this->makeProduct();
        $this->fillCart($owner, [[$product, 3]]);
        $this->pincode();

        $this->actingAs($other, 'sanctum')
            ->postJson('/api/orders', $this->address())
            ->assertStatus(422)
            ->assertJsonPath('message', 'Your cart is empty.');

        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseCount('cart_items', 1);
    }

    public function test_placing_an_order_links_the_customer_business_profile(): void
    {
        $user = User::factory()->create(['phone' => '9876543600']);
        $product = $this->makeProduct();
        $this->fillCart($user, [[$product, 1]]);
        $this->pincode();

        $this->actingAs($user, 'sanctum')
            ->postJson('/api/orders', $this->address())
            ->assertCreated();

        $order = Order::query()->firstOrFail();

        $this->assertNotNull($order->customer_id);
        $this->assertSame($user->id, $order->user_id);

        $customer = Customer::findOrFail($order->customer_id);
        $this->assertSame($user->id, $customer->user_id);
        $this->assertSame('Asha Rao', $customer->billing_name);
        $this->assertSame('12-3, Green Street', $customer->delivery_address);
        $this->assertMatchesRegularExpression('/^CUS-\d{6}$/', (string) $customer->customer_code);
    }

    public function test_dummy_payment_placeholder_is_linked_to_the_customer_profile(): void
    {
        $user = User::factory()->create(['phone' => '9876543601']);
        $product = $this->makeProduct();
        $this->fillCart($user, [[$product, 1]]);
        $this->pincode();

        $response = $this->actingAs($user, 'sanctum')
            ->postJson('/api/checkout/pay', ['pincode' => '500001'])
            ->assertOk()
            ->assertJsonPath('status', 'PAID')
            ->assertJsonPath('payment_status', 'PAID');

        $order = Order::query()->firstOrFail();
        $payment = Payment::query()->firstOrFail();

        $this->assertNotNull($order->customer_id);
        $this->assertSame($user->id, $order->customer()->firstOrFail()->user_id);
        $this->assertMatchesRegularExpression('/^ORD-\d{12}[A-Z0-9]{4}$/', (string) $order->order_number);
        $this->assertMatchesRegularExpression('/^PAY-\d{12}[A-Z0-9]{4}$/', (string) $payment->payment_number);
        $this->assertSame($payment->payment_number, $response->json('paymentNumber'));
        $this->assertStringStartsWith('DUM-', (string) $response->json('gatewayReference'));
        $this->assertNotSame($payment->payment_number, $payment->payment_reference);
        $this->assertSame($order->id, $payment->order_id);
        $this->assertSame($order->order_number, $payment->gateway_order_id);
        $this->assertSame($payment->payment_reference, $payment->gateway_payment_id);
        $this->assertSame($payment->payment_reference, $payment->provider_reference);
        $this->assertSame(Payment::STATUS_PAID, $payment->status);
        $this->assertSame(Order::PAYMENT_PAID, $order->payment_status);
    }

    public function test_checkout_pay_retry_reuses_the_persisted_payment_number(): void
    {
        $user = User::factory()->create(['phone' => '9876543603']);
        $product = $this->makeProduct();
        $this->fillCart($user, [[$product, 1]]);
        $this->pincode();

        $first = $this->actingAs($user, 'sanctum')
            ->postJson('/api/checkout/pay', ['pincode' => '500001'])
            ->assertOk();

        $second = $this->actingAs($user, 'sanctum')
            ->postJson('/api/checkout/pay', ['pincode' => '500001'])
            ->assertOk();

        $payment = Payment::query()->firstOrFail();

        $this->assertSame(1, Order::query()->count());
        $this->assertSame(1, Payment::query()->count());
        $this->assertMatchesRegularExpression('/^PAY-\d{12}[A-Z0-9]{4}$/', (string) $payment->payment_number);
        $this->assertSame($payment->payment_number, $first->json('paymentNumber'));
        $this->assertSame($payment->payment_number, $second->json('paymentNumber'));
        $this->assertSame($first->json('paymentNumber'), $second->json('paymentNumber'));
    }

    public function test_payment_record_failure_rolls_back_order_creation(): void
    {
        $user = User::factory()->create(['phone' => '9876543602']);
        $product = $this->makeProduct();
        $cart = $this->fillCart($user, [[$product, 1]]);
        $this->pincode();

        $event = 'eloquent.creating: '.Payment::class;
        Event::listen($event, static function (): void {
            throw new RuntimeException('Forced payment record failure.');
        });

        try {
            $this->actingAs($user, 'sanctum')
                ->postJson('/api/checkout/pay', ['pincode' => '500001'])
                ->assertStatus(500);
        } finally {
            Event::forget($event);
        }

        $this->assertSame(0, Order::query()->count());
        $this->assertSame(0, Payment::query()->count());
        $this->assertSame(1, CartItem::query()->where('cart_id', $cart->id)->count());
        $this->assertSame(Cart::STATUS_ACTIVE, $cart->fresh()->status);
    }
}
