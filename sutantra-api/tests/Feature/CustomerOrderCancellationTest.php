<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\OrderRefund;
use App\Models\Payment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CustomerOrderCancellationTest extends TestCase
{
    use RefreshDatabase;

    private int $sequence = 0;

    private function customer(): User
    {
        return User::factory()->create(['role' => User::ROLE_USER]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function order(User $customer, string $status, array $overrides = []): Order
    {
        $this->sequence++;

        return Order::create(array_merge([
            'user_id' => $customer->id,
            'customer_name' => 'Cancel Customer',
            'customer_phone' => '9'.str_pad((string) (920000000 + $this->sequence), 9, '0', STR_PAD_LEFT),
            'customer_email' => 'cancel'.$this->sequence.'@example.test',
            'delivery_address' => 'Test address',
            'status' => $status,
            'payment_status' => Order::PAYMENT_PENDING,
            'total_amount' => '1000.00',
            'currency' => 'INR',
        ], $overrides));
    }

    private function cancel(User $customer, Order $order)
    {
        return $this->actingAs($customer, 'sanctum')
            ->postJson("/api/orders/{$order->id}/cancel");
    }

    public function test_customer_can_cancel_every_status_except_restricted_ones(): void
    {
        $customer = $this->customer();
        $allowedStatuses = [
            'ORDER_PLACED',
            'ORDER_CONFIRMED',
            'PROCESSING',
            'PREPARING',
            'READY_FOR_PICKUP',
            'ON_HOLD',
        ];

        foreach ($allowedStatuses as $status) {
            $order = $this->order($customer, $status);

            $this->cancel($customer, $order)
                ->assertOk()
                ->assertJsonPath('message', 'Order cancelled successfully.')
                ->assertJsonPath('data.status', Order::STATUS_CANCELLED);

            $this->assertSame(Order::STATUS_CANCELLED, $order->fresh()->status);
        }
    }

    public function test_restricted_statuses_cannot_be_cancelled_directly(): void
    {
        $customer = $this->customer();
        $restrictedStatuses = [
            'OUT_FOR_DELIVERY' => 'Orders that are out for delivery cannot be cancelled.',
            'DELIVERED' => 'Delivered orders cannot be cancelled.',
            'CANCELLED' => 'This order has already been cancelled.',
            'SHIPPED' => 'Orders that are out for delivery cannot be cancelled.',
        ];

        foreach ($restrictedStatuses as $status => $expectedMessage) {
            $order = $this->order($customer, $status);

            $this->cancel($customer, $order)
                ->assertUnprocessable()
                ->assertJsonValidationErrors('order')
                ->assertJsonPath('errors.order.0', $expectedMessage);

            $this->assertSame($status, $order->fresh()->status);
        }
    }

    public function test_customer_cannot_cancel_another_customers_order(): void
    {
        $owner = $this->customer();
        $otherCustomer = $this->customer();
        $order = $this->order($owner, 'ORDER_PLACED');

        $this->cancel($otherCustomer, $order)->assertForbidden();

        $this->assertSame('ORDER_PLACED', $order->fresh()->status);
    }

    public function test_order_payload_exposes_server_derived_cancellation_eligibility(): void
    {
        $customer = $this->customer();
        $eligible = $this->order($customer, 'READY_FOR_PICKUP');
        $blocked = $this->order($customer, 'OUT_FOR_DELIVERY');

        $this->actingAs($customer, 'sanctum')
            ->getJson('/api/orders')
            ->assertOk()
            ->assertJsonPath('data.0.canCancel', false)
            ->assertJsonPath('data.1.canCancel', true);

        $this->actingAs($customer, 'sanctum')
            ->getJson("/api/orders/{$eligible->id}")
            ->assertOk()
            ->assertJsonPath('data.canCancel', true);

        $this->actingAs($customer, 'sanctum')
            ->getJson("/api/orders/{$blocked->id}")
            ->assertOk()
            ->assertJsonPath('data.canCancel', false);
    }

    public function test_unauthenticated_cancellation_is_rejected(): void
    {
        $customer = $this->customer();
        $order = $this->order($customer, 'ORDER_PLACED');

        $this->postJson("/api/orders/{$order->id}/cancel")->assertUnauthorized();

        $this->assertSame('ORDER_PLACED', $order->fresh()->status);
    }

    public function test_repeated_cancellation_is_safely_rejected(): void
    {
        $customer = $this->customer();
        $order = $this->order($customer, 'ORDER_PLACED');

        $this->cancel($customer, $order)->assertOk();
        $this->cancel($customer, $order)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('order');

        $this->assertSame(Order::STATUS_CANCELLED, $order->fresh()->status);
    }

    public function test_paid_order_cancellation_preserves_payment_and_creates_no_refund(): void
    {
        $customer = $this->customer();
        $order = $this->order($customer, 'PROCESSING', ['payment_status' => Order::PAYMENT_PAID]);
        $payment = Payment::create([
            'order_id' => $order->id,
            'gateway' => 'DUMMY',
            'payment_method' => 'UPI',
            'payment_reference' => 'PAYREF-CANCEL-TEST',
            'amount' => '1000.00',
            'currency' => 'INR',
            'status' => Payment::STATUS_PAID,
            'payment_status' => Payment::STATUS_PAID,
        ]);

        $this->cancel($customer, $order)->assertOk();

        $this->assertSame(Order::STATUS_CANCELLED, $order->fresh()->status);
        $this->assertSame(Order::PAYMENT_PAID, $order->fresh()->payment_status);
        $this->assertSame(Payment::STATUS_PAID, $payment->fresh()->payment_status);
        $this->assertSame('PAYREF-CANCEL-TEST', $payment->fresh()->payment_reference);
        $this->assertSame(0, OrderRefund::query()->where('order_id', $order->id)->count());
    }
}
