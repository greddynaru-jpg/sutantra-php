<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class UserRoleAssignmentTest extends TestCase
{
    use RefreshDatabase;

    private function makeUser(string $role): User
    {
        return User::factory()->create([
            'role' => $role,
            'phone' => fake()->unique()->numerify('9#########'),
        ]);
    }

    private function makeRole(string $code, string $name, bool $active = true): Role
    {
        return Role::create([
            'code' => $code,
            'name' => $name,
            'is_active' => $active,
        ]);
    }

    public function test_super_admin_creates_user_with_database_role(): void
    {
        $super = $this->makeUser(User::ROLE_SUPER_ADMIN);
        $role = $this->makeRole('ORDER_MANAGER', 'Order Manager');

        $response = $this->actingAs($super, 'sanctum')->postJson('/api/admin/users', [
            'name' => 'New Manager',
            'email' => 'manager@example.com',
            'phone' => '9876543210',
            'password' => 'secret123',
            'role' => User::ROLE_USER,
            'role_ids' => [$role->id],
        ]);

        $response->assertCreated()
            ->assertJsonPath('data.roles.0.id', $role->id)
            ->assertJsonPath('data.roles.0.code', 'ORDER_MANAGER');

        $this->assertDatabaseHas('user_roles', [
            'user_id' => $response->json('data.id'),
            'role_id' => $role->id,
        ]);
    }

    public function test_edit_updates_database_role_without_changing_unrelated_user_fields(): void
    {
        $super = $this->makeUser(User::ROLE_SUPER_ADMIN);
        $target = $this->makeUser(User::ROLE_USER);
        $old = $this->makeRole('STAFF', 'Staff');
        $new = $this->makeRole('OPERATIONS_MANAGER', 'Operations Manager');
        $target->appRoles()->attach($old);

        $this->actingAs($super, 'sanctum')->putJson('/api/admin/users/'.$target->id, [
            'name' => 'Renamed User',
            'email' => $target->email,
            'phone' => $target->phone,
            'role' => User::ROLE_USER,
            'role_ids' => [$new->id],
        ])->assertOk()->assertJsonPath('data.roles.0.id', $new->id);

        $this->assertDatabaseMissing('user_roles', [
            'user_id' => $target->id,
            'role_id' => $old->id,
        ]);
        $this->assertDatabaseHas('user_roles', [
            'user_id' => $target->id,
            'role_id' => $new->id,
        ]);
        $this->assertSame('USER', $target->fresh()->role);
    }

    public function test_role_assignments_are_preserved_when_update_omits_role_ids(): void
    {
        $super = $this->makeUser(User::ROLE_SUPER_ADMIN);
        $target = $this->makeUser(User::ROLE_USER);
        $role = $this->makeRole('STAFF', 'Staff');
        $target->appRoles()->attach($role);

        $this->actingAs($super, 'sanctum')->putJson('/api/admin/users/'.$target->id, [
            'name' => 'Only Name Changed',
            'email' => $target->email,
            'phone' => $target->phone,
            'role' => User::ROLE_USER,
        ])->assertOk();

        $this->assertDatabaseHas('user_roles', [
            'user_id' => $target->id,
            'role_id' => $role->id,
        ]);
    }

    public function test_users_listing_displays_database_role_names(): void
    {
        $super = $this->makeUser(User::ROLE_SUPER_ADMIN);
        $target = $this->makeUser(User::ROLE_USER);
        $role = $this->makeRole('BUSINESS_ADMIN', 'Business Administrator');
        $target->appRoles()->attach($role);

        $this->actingAs($super, 'sanctum')->getJson('/api/admin/users')
            ->assertOk()
            ->assertJsonPath('data.1.roles.0.name', 'Business Administrator');
    }

    public function test_new_active_role_appears_in_available_roles_endpoint(): void
    {
        $admin = $this->makeUser(User::ROLE_ADMIN);
        $this->makeRole('ORDER_MANAGER', 'Order Manager');

        $this->actingAs($admin, 'sanctum')->getJson('/api/admin/users/available-roles')
            ->assertOk()
            ->assertJsonFragment(['code' => 'ORDER_MANAGER']);
    }

    public function test_inactive_role_cannot_be_newly_assigned(): void
    {
        $super = $this->makeUser(User::ROLE_SUPER_ADMIN);
        $role = $this->makeRole('STAFF', 'Staff', false);

        $this->actingAs($super, 'sanctum')->postJson('/api/admin/users', [
            'name' => 'Blocked',
            'email' => 'blocked@example.com',
            'phone' => '9876543211',
            'password' => 'secret123',
            'role' => User::ROLE_USER,
            'role_ids' => [$role->id],
        ])->assertStatus(422)->assertJsonValidationErrors('role_ids.0');

        $this->assertDatabaseCount('users', 1);
    }

    public function test_admin_cannot_assign_privileged_database_role(): void
    {
        $admin = $this->makeUser(User::ROLE_ADMIN);
        $customer = $this->makeRole(Role::CUSTOMER, 'Customer');
        $privileged = $this->makeRole('PARTNER_DIRECTOR', 'Partner / Director');

        $this->actingAs($admin, 'sanctum')->postJson('/api/admin/users', [
            'name' => 'Escalation',
            'email' => 'escalation@example.com',
            'phone' => '9876543212',
            'password' => 'secret123',
            'role' => User::ROLE_USER,
            'role_ids' => [$privileged->id],
        ])->assertStatus(403);

        $this->actingAs($admin, 'sanctum')->postJson('/api/admin/users', [
            'name' => 'Customer User',
            'email' => 'customer@example.com',
            'phone' => '9876543213',
            'password' => 'secret123',
            'role' => User::ROLE_USER,
            'role_ids' => [$customer->id],
        ])->assertCreated();
    }

    public function test_duplicate_role_ids_are_stored_once(): void
    {
        $super = $this->makeUser(User::ROLE_SUPER_ADMIN);
        $role = $this->makeRole('STAFF', 'Staff');

        $response = $this->actingAs($super, 'sanctum')->postJson('/api/admin/users', [
            'name' => 'No Duplicates',
            'email' => 'nodupes@example.com',
            'phone' => '9876543214',
            'password' => 'secret123',
            'role' => User::ROLE_USER,
            'role_ids' => [$role->id, $role->id],
        ])->assertCreated();

        $this->assertDatabaseCount('user_roles', 1);
        $this->assertDatabaseHas('user_roles', [
            'user_id' => $response->json('data.id'),
            'role_id' => $role->id,
        ]);
    }
}
