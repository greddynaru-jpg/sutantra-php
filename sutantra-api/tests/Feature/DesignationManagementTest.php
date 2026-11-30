<?php

namespace Tests\Feature;

use App\Models\Designation;
use App\Models\Employee;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DesignationManagementTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_can_manage_designations_from_the_database(): void
    {
        $admin = $this->admin();

        $created = $this->actingAs($admin, 'sanctum')->postJson('/api/admin/designations', [
            'name' => 'Kitchen Lead',
            'description' => 'Runs the kitchen shift',
        ])->assertCreated()->json('data');

        $this->assertSame('KITCHEN_LEAD', $created['code']);
        $this->assertTrue($created['isActive']);

        $this->actingAs($admin, 'sanctum')->putJson("/api/admin/designations/{$created['id']}", [
            'code' => $created['code'],
            'name' => 'Head Cook',
            'description' => 'Updated responsibility',
        ])->assertOk()->assertJsonPath('data.name', 'Head Cook');

        $this->actingAs($admin, 'sanctum')->patchJson("/api/admin/designations/{$created['id']}/active", [
            'is_active' => false,
        ])->assertOk()->assertJsonPath('data.isActive', false);

        $this->actingAs($admin, 'sanctum')->getJson('/api/admin/designations?is_active=false')
            ->assertOk()
            ->assertJsonPath('data.0.name', 'Head Cook');

        $this->assertNotNull(Designation::find($created['id']));
    }

    public function test_employee_designation_is_master_linked_filterable_and_history_safe(): void
    {
        $admin = $this->admin();
        $cook = $this->designation(['name' => 'Cook', 'code' => 'COOK']);
        $supervisor = $this->designation(['name' => 'Supervisor', 'code' => 'SUPERVISOR']);

        $created = $this->actingAs($admin, 'sanctum')->postJson('/api/admin/employees', [
            'name' => 'Master linked employee',
            'designation_id' => $cook->id,
            'joining_date' => '2026-11-01',
        ])->assertCreated()->json('data');

        $this->assertSame($cook->id, $created['designationId']);
        $this->assertSame('Cook', $created['designation']);
        $this->assertSame('COOK', $created['designationCode']);

        $this->actingAs($admin, 'sanctum')->patchJson(
            "/api/admin/employees/{$created['id']}/designation",
            ['designation_id' => $supervisor->id]
        )->assertOk()
            ->assertJsonPath('data.designationId', $supervisor->id)
            ->assertJsonPath('data.designation', 'Supervisor');

        $this->actingAs($admin, 'sanctum')->getJson("/api/admin/employees?designation_id={$supervisor->id}")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.designationName', 'Supervisor');

        $supervisor->update(['is_active' => false]);

        $this->actingAs($admin, 'sanctum')->postJson('/api/admin/employees', [
            'name' => 'Cannot use inactive designation',
            'designation_id' => $supervisor->id,
            'joining_date' => '2026-11-01',
        ])->assertStatus(422)->assertJsonValidationErrors('designation_id');

        $this->assertSame('Supervisor', Employee::findOrFail($created['id'])->designation);
        $this->assertNotNull(Designation::find($supervisor->id));
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function designation(array $attributes = []): Designation
    {
        return Designation::create(array_merge([
            'name' => 'Cook',
            'code' => 'COOK',
            'description' => null,
            'is_active' => true,
        ], $attributes));
    }

    private function admin(): User
    {
        $admin = User::factory()->create([
            'role' => User::ROLE_ADMIN,
            'phone' => fake()->unique()->numerify('9#########'),
        ]);
        $admin->appRoles()->attach(Role::where('code', User::ROLE_ADMIN)->firstOrFail());

        return $admin;
    }
}
