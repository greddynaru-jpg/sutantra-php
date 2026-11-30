<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Employee;
use App\Models\Partner;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class UserBusinessProfileTest extends TestCase
{
    use RefreshDatabase;

    public function test_one_user_can_hold_all_three_business_profiles_without_role_changes(): void
    {
        $admin = User::factory()->create([
            'role' => User::ROLE_ADMIN,
            'phone' => '9876543510',
        ]);
        $user = User::factory()->create([
            'role' => User::ROLE_USER,
            'phone' => '9876543511',
        ]);

        $customer = Customer::create(['name' => 'Person as customer', 'user_id' => $user->id]);
        $employee = Employee::create([
            'name' => 'Person as employee',
            'user_id' => $user->id,
            'designation' => 'Supervisor',
            'joining_date' => '2026-01-01',
        ]);
        $partner = Partner::create([
            'name' => 'Person as partner',
            'user_id' => $user->id,
        ]);

        $response = $this->actingAs($admin, 'sanctum')
            ->getJson('/api/admin/users?search='.urlencode($user->email))
            ->assertOk();

        $payload = collect($response->json('data'))->firstWhere('id', $user->id);
        $this->assertNotNull($payload);
        $this->assertSame($customer->id, $payload['profiles']['customer']['id']);
        $this->assertSame($employee->id, $payload['profiles']['employee']['id']);
        $this->assertSame('Supervisor', $payload['profiles']['employee']['designation']);
        $this->assertSame($partner->id, $payload['profiles']['partner']['id']);

        $this->assertSame(User::ROLE_USER, $user->fresh()->role);
    }

    public function test_auth_me_does_not_expose_business_profile_summary(): void
    {
        $user = User::factory()->create([
            'role' => User::ROLE_USER,
            'phone' => '9876543520',
        ]);
        Customer::create(['name' => 'Private customer', 'user_id' => $user->id]);

        $token = $user->createToken('test')->plainTextToken;

        $response = $this->withToken($token)->getJson('/api/auth/me')->assertOk();

        $this->assertArrayNotHasKey('profiles', $response->json());
    }
}
