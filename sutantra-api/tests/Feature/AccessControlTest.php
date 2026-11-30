<?php

namespace Tests\Feature;

use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AccessControlTest extends TestCase
{
    use RefreshDatabase;

    public function test_new_admin_endpoints_require_a_database_permission(): void
    {
        $admin = $this->admin(false);

        $this->actingAs($admin, 'sanctum')->getJson('/api/admin/designations')
            ->assertForbidden();

        $admin->appRoles()->attach(Role::where('code', User::ROLE_ADMIN)->firstOrFail());

        $this->actingAs($admin, 'sanctum')->getJson('/api/admin/designations')
            ->assertOk();
    }

    public function test_inactive_roles_and_permissions_do_not_grant_access(): void
    {
        $admin = $this->admin(false);
        $role = Role::create([
            'code' => 'KITCHEN',
            'name' => 'Kitchen',
            'is_active' => true,
        ]);
        $admin->appRoles()->attach($role);
        $permission = Permission::where('code', 'designations.view')->firstOrFail();

        $this->actingAs($admin, 'sanctum')->getJson('/api/admin/designations')->assertForbidden();

        $this->actingAs($this->admin(), 'sanctum')->putJson("/api/admin/roles/{$role->id}/permissions", [
            'permissions' => [$permission->id],
        ])->assertOk()->assertJsonPath('data.0.code', 'designations.view');

        $this->actingAs($admin, 'sanctum')->getJson('/api/admin/designations')->assertOk();

        $permission->update(['is_active' => false]);
        $this->actingAs($admin, 'sanctum')->getJson('/api/admin/designations')->assertForbidden();

        $permission->update(['is_active' => true]);
        $this->actingAs($this->admin(), 'sanctum')->patchJson("/api/admin/roles/{$role->id}/active", [
            'is_active' => false,
        ])->assertOk();
        $this->actingAs($admin, 'sanctum')->getJson('/api/admin/designations')->assertForbidden();
    }

    public function test_user_can_hold_multiple_roles_and_assignments_are_viewable(): void
    {
        $manager = $this->admin();
        $target = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $ops = Role::create(['code' => 'OPERATIONS', 'name' => 'Operations']);
        $kitchen = Role::create(['code' => 'KITCHEN', 'name' => 'Kitchen']);
        $viewPermission = Permission::where('code', 'designations.view')->firstOrFail();
        $createPermission = Permission::where('code', 'designations.create')->firstOrFail();

        $ops->permissions()->attach($viewPermission);
        $kitchen->permissions()->attach($createPermission);

        $this->actingAs($manager, 'sanctum')->putJson("/api/admin/users/{$target->id}/roles", [
            'roles' => [$ops->id, $kitchen->id],
        ])->assertOk()->assertJsonCount(2, 'data');

        $this->assertSame(2, $target->appRoles()->count());
        $this->assertTrue($target->hasPermission('designations.view'));
        $this->assertTrue($target->hasPermission('designations.create'));

        $this->actingAs($manager, 'sanctum')->getJson("/api/admin/users/{$target->id}/roles")
            ->assertOk()
            ->assertJsonCount(2, 'data');

        $this->actingAs($manager, 'sanctum')->getJson("/api/admin/roles/{$ops->id}/users")
            ->assertOk()
            ->assertJsonPath('data.0.id', $target->id);

        $this->actingAs($manager, 'sanctum')->getJson("/api/admin/roles/{$ops->id}/permissions")
            ->assertOk()
            ->assertJsonPath('data.0.code', 'designations.view');
    }

    public function test_super_admin_bypass_and_privileged_role_guards(): void
    {
        $superAdmin = User::factory()->create(['role' => User::ROLE_SUPER_ADMIN]);
        $manager = $this->admin();
        $superRole = Role::where('code', User::ROLE_SUPER_ADMIN)->firstOrFail();
        $normalUser = User::factory()->create(['role' => User::ROLE_USER]);

        $this->actingAs($superAdmin, 'sanctum')->getJson('/api/admin/designations')->assertOk();

        $this->actingAs($manager, 'sanctum')->patchJson("/api/admin/roles/{$superRole->id}/active", [
            'is_active' => false,
        ])->assertStatus(422)->assertJsonValidationErrors('is_active');

        $this->actingAs($manager, 'sanctum')->putJson("/api/admin/roles/{$superRole->id}/permissions", [
            'permissions' => [],
        ])->assertStatus(422)->assertJsonValidationErrors('permissions');

        $this->actingAs($manager, 'sanctum')->putJson("/api/admin/users/{$normalUser->id}/roles", [
            'roles' => [$superRole->id],
        ])->assertStatus(422)->assertJsonValidationErrors('roles');
    }

    private function admin(bool $withSeededRole = true): User
    {
        $admin = User::factory()->create([
            'role' => User::ROLE_ADMIN,
            'phone' => fake()->unique()->numerify('9#########'),
        ]);

        if ($withSeededRole) {
            $admin->appRoles()->attach(Role::where('code', User::ROLE_ADMIN)->firstOrFail());
        }

        return $admin;
    }
}
