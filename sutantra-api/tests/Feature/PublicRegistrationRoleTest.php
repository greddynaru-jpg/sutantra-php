<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PublicRegistrationRoleTest extends TestCase
{
    use RefreshDatabase;

    private function customerRole(bool $active = true): Role
    {
        return Role::create([
            'code' => Role::CUSTOMER,
            'name' => 'Customer',
            'is_active' => $active,
        ]);
    }

    /** @return array<string, string> */
    private function payload(string $email = 'new@example.com'): array
    {
        return [
            'name' => 'New Customer',
            'email' => $email,
            'phone' => '9876500001',
            'password' => 'password123',
            'password_confirmation' => 'password123',
        ];
    }

    public function test_registration_assigns_the_customer_role_by_code(): void
    {
        $role = $this->customerRole();

        $this->postJson('/api/auth/register', $this->payload())->assertCreated();

        $user = User::where('email', 'new@example.com')->firstOrFail();

        $this->assertSame(User::ROLE_USER, $user->role);
        $this->assertDatabaseHas('user_roles', [
            'user_id' => $user->id,
            'role_id' => $role->id,
        ]);
    }

    public function test_registration_fails_safely_when_customer_role_is_missing(): void
    {
        $this->postJson('/api/auth/register', $this->payload())
            ->assertStatus(422)
            ->assertJsonValidationErrors('email');

        $this->assertDatabaseCount('users', 0);
        $this->assertDatabaseCount('user_roles', 0);
    }

    public function test_registration_fails_safely_when_customer_role_is_inactive(): void
    {
        $this->customerRole(false);

        $this->postJson('/api/auth/register', $this->payload())
            ->assertStatus(422)
            ->assertJsonValidationErrors('email');

        $this->assertDatabaseCount('users', 0);
        $this->assertDatabaseCount('user_roles', 0);
    }

    public function test_public_registration_cannot_assign_a_privileged_role(): void
    {
        $customer = $this->customerRole();
        $privileged = Role::create([
            'code' => 'PARTNER_DIRECTOR',
            'name' => 'Partner / Director',
        ]);

        $this->postJson('/api/auth/register', array_merge($this->payload(), [
            'role' => User::ROLE_ADMIN,
            'role_id' => $privileged->id,
            'role_ids' => [$privileged->id],
        ]))->assertCreated();

        $user = User::where('email', 'new@example.com')->firstOrFail();

        $this->assertSame(User::ROLE_USER, $user->role);
        $this->assertDatabaseCount('user_roles', 1);
        $this->assertDatabaseHas('user_roles', [
            'user_id' => $user->id,
            'role_id' => $customer->id,
        ]);
        $this->assertDatabaseMissing('user_roles', [
            'user_id' => $user->id,
            'role_id' => $privileged->id,
        ]);
    }

    public function test_existing_user_roles_are_unchanged_by_a_new_registration(): void
    {
        $customer = $this->customerRole();
        $existing = User::factory()->create([
            'role' => User::ROLE_ADMIN,
            'phone' => '9876500002',
        ]);
        $existingRole = Role::create([
            'code' => 'BUSINESS_ADMIN',
            'name' => 'Business Administrator',
        ]);
        $existing->appRoles()->attach($existingRole);

        $this->postJson('/api/auth/register', $this->payload('second@example.com'))->assertCreated();

        $this->assertDatabaseHas('user_roles', [
            'user_id' => $existing->id,
            'role_id' => $existingRole->id,
        ]);
        $this->assertSame(User::ROLE_ADMIN, $existing->fresh()->role);
        $this->assertDatabaseHas('user_roles', [
            'user_id' => User::where('email', 'second@example.com')->value('id'),
            'role_id' => $customer->id,
        ]);
    }
}
