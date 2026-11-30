<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CustomerProfileTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::factory()->create([
            'role' => User::ROLE_ADMIN,
            'phone' => fake()->unique()->numerify('9#########'),
        ]);
    }

    public function test_admin_can_create_customer_without_a_login_account(): void
    {
        $response = $this->actingAs($this->admin(), 'sanctum')->postJson('/api/admin/customers', [
            'name' => 'Walk-in Customer',
            'phone' => '9999999999',
            'email' => 'walkin@example.com',
            'billing_name' => 'Walk-in Customer',
            'billing_address' => '1 Main Street',
            'billing_city' => 'Hyderabad',
            'billing_state' => 'Telangana',
            'billing_pincode' => '500001',
        ])->assertCreated()->assertJsonPath('data.name', 'Walk-in Customer');

        $customer = Customer::findOrFail($response->json('data.id'));

        $this->assertNull($customer->user_id);
        $this->assertMatchesRegularExpression('/^CUS-\d{6}$/', (string) $customer->customer_code);
        $this->assertSame('1 Main Street', $customer->delivery_address);
    }

    public function test_user_link_is_optional_but_unique_per_customer_profile(): void
    {
        $admin = $this->admin();
        $user = User::factory()->create(['phone' => '9876543210']);

        $this->actingAs($admin, 'sanctum')->postJson('/api/admin/customers', [
            'name' => 'Linked customer',
            'user_id' => $user->id,
        ])->assertCreated();

        $this->actingAs($admin, 'sanctum')->postJson('/api/admin/customers', [
            'name' => 'Duplicate link',
            'user_id' => $user->id,
        ])->assertStatus(422)->assertJsonValidationErrors('user_id');

        $this->assertSame(1, Customer::where('user_id', $user->id)->count());
    }

    public function test_delivery_fields_can_be_managed_independently(): void
    {
        $admin = $this->admin();
        $customer = Customer::create([
            'name' => 'Original',
            'delivery_same_as_billing' => true,
            'billing_name' => 'Original',
            'billing_address' => 'Billing street',
        ]);

        $this->actingAs($admin, 'sanctum')->putJson("/api/admin/customers/{$customer->id}", [
            'name' => 'Updated',
            'delivery_same_as_billing' => false,
            'delivery_name' => 'Delivery desk',
            'delivery_address' => '2 Lane',
            'delivery_city' => 'Delhi',
            'delivery_state' => 'DL',
            'delivery_pincode' => '110001',
        ])->assertOk()->assertJsonPath('data.name', 'Updated');

        $customer->refresh();
        $this->assertFalse($customer->delivery_same_as_billing);
        $this->assertSame('2 Lane', $customer->delivery_address);
        $this->assertSame('Billing street', $customer->billing_address);
    }

    public function test_customer_can_be_deactivated_without_deletion(): void
    {
        $admin = $this->admin();
        $customer = Customer::create(['name' => 'Active customer']);

        $this->actingAs($admin, 'sanctum')->patchJson(
            "/api/admin/customers/{$customer->id}/status",
            ['status' => Customer::STATUS_INACTIVE]
        )->assertOk()->assertJsonPath('data.status', Customer::STATUS_INACTIVE);

        $this->assertNotNull(Customer::find($customer->id));
    }

    public function test_non_admin_cannot_manage_customer_profiles(): void
    {
        $customer = Customer::create(['name' => 'Restricted']);

        $this->actingAs(User::factory()->create(['phone' => '9876543211']), 'sanctum')
            ->getJson('/api/admin/customers')
            ->assertForbidden();

        $this->actingAs(User::factory()->create(['phone' => '9876543212']), 'sanctum')
            ->getJson("/api/admin/customers/{$customer->id}")
            ->assertForbidden();
    }

    public function test_backfill_command_is_idempotent(): void
    {
        $user = User::factory()->create([
            'role' => User::ROLE_USER,
            'phone' => '9876543220',
        ]);
        $admin = User::factory()->create([
            'role' => User::ROLE_ADMIN,
            'phone' => '9876543221',
        ]);

        $this->artisan('business-profiles:backfill', ['--dry-run' => true])->assertSuccessful();
        $this->assertSame(0, Customer::count());

        $this->artisan('business-profiles:backfill')->assertSuccessful();
        $this->assertSame(1, Customer::count());
        $this->assertNotNull($user->fresh()->customer);
        $this->assertNull($admin->fresh()->customer);

        $this->artisan('business-profiles:backfill')->assertSuccessful();
        $this->assertSame(1, Customer::count());
    }
}
