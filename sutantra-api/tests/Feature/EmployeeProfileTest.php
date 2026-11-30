<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\EmployeeStatusHistory;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class EmployeeProfileTest extends TestCase
{
    use RefreshDatabase;

    private function designation(string $name): \App\Models\Designation
    {
        return \App\Models\Designation::create([
            'name' => $name,
            'code' => \Illuminate\Support\Str::upper(\Illuminate\Support\Str::slug($name, '_')),
            'is_active' => true,
        ]);
    }

    private function admin(): User
    {
        $admin = User::factory()->create([
            'role' => User::ROLE_ADMIN,
            'phone' => fake()->unique()->numerify('9#########'),
        ]);

        // The permission layer is additive; the seeded ADMIN role already owns
        // every employee permission from the migration.
        $admin->appRoles()->attach(Role::where('code', User::ROLE_ADMIN)->firstOrFail());

        return $admin;
    }

    public function test_admin_can_create_employee_with_designation_and_initial_history(): void
    {
        $cook = $this->designation('Cook');

        $response = $this->actingAs($this->admin(), 'sanctum')->postJson('/api/admin/employees', [
            'name' => 'Ravi Kumar',
            'phone' => '9876543310',
            'email' => 'ravi@example.com',
            'designation_id' => $cook->id,
            'joining_date' => '2026-11-01',
        ])->assertCreated()
            ->assertJsonPath('data.designation', 'Cook')
            ->assertJsonPath('data.designationId', $cook->id);

        $employee = Employee::findOrFail($response->json('data.id'));

        $this->assertMatchesRegularExpression('/^EMP-\d{6}$/', (string) $employee->employee_code);
        $this->assertSame(Employee::STATUS_ACTIVE, $employee->employment_status);
        $this->assertSame(1, $employee->statusHistories()->count());
        $this->assertSame(Employee::STATUS_ACTIVE, $employee->statusHistories()->first()->status);
    }

    public function test_employee_user_link_is_optional_and_unique(): void
    {
        $admin = $this->admin();
        $user = User::factory()->create(['phone' => '9876543320']);
        $designation = $this->designation('Delivery Executive');

        $this->actingAs($admin, 'sanctum')->postJson('/api/admin/employees', [
            'name' => 'Delivery Executive',
            'designation_id' => $designation->id,
            'joining_date' => '2026-11-01',
            'user_id' => $user->id,
        ])->assertCreated();

        $this->actingAs($admin, 'sanctum')->postJson('/api/admin/employees', [
            'name' => 'Duplicate link',
            'designation_id' => $designation->id,
            'joining_date' => '2026-11-01',
            'user_id' => $user->id,
        ])->assertStatus(422)->assertJsonValidationErrors('user_id');

        $this->assertSame(1, Employee::where('user_id', $user->id)->count());
    }

    public function test_status_changes_are_appended_to_history(): void
    {
        $admin = $this->admin();
        $employee = Employee::create([
            'name' => 'Exit employee',
            'designation' => 'Cook',
            'joining_date' => '2026-01-01',
            'employment_status' => Employee::STATUS_ACTIVE,
        ]);
        EmployeeStatusHistory::create([
            'employee_id' => $employee->id,
            'status' => Employee::STATUS_ACTIVE,
            'effective_date' => '2026-01-01',
            'reason' => 'Initial status',
        ]);

        $this->actingAs($admin, 'sanctum')->postJson(
            "/api/admin/employees/{$employee->id}/status",
            [
                'status' => Employee::STATUS_RESIGNED,
                'effective_date' => '2026-10-31',
                'reason' => 'Personal reasons',
            ]
        )->assertOk()->assertJsonPath('data.employmentStatus', Employee::STATUS_RESIGNED);

        $this->assertSame(2, $employee->statusHistories()->count());
        $this->assertSame(
            Employee::STATUS_RESIGNED,
            $employee->statusHistories()->orderByDesc('id')->first()->status
        );
        $this->assertNotNull(Employee::find($employee->id));

        $this->actingAs($admin, 'sanctum')->postJson(
            "/api/admin/employees/{$employee->id}/status",
            [
                'status' => Employee::STATUS_ACTIVE,
                'effective_date' => '2026-11-15',
                'reason' => 'Rehired',
            ]
        )->assertOk()->assertJsonPath('data.employmentStatus', Employee::STATUS_ACTIVE);

        $this->assertSame(3, $employee->statusHistories()->count());
    }

    public function test_same_status_change_is_rejected(): void
    {
        $employee = Employee::create([
            'name' => 'Active employee',
            'designation' => 'Supervisor',
            'joining_date' => '2026-01-01',
            'employment_status' => Employee::STATUS_ACTIVE,
        ]);

        $this->actingAs($this->admin(), 'sanctum')->postJson(
            "/api/admin/employees/{$employee->id}/status",
            [
                'status' => Employee::STATUS_ACTIVE,
                'effective_date' => '2026-11-19',
            ]
        )->assertStatus(422)->assertJsonValidationErrors('status');
    }

    public function test_designation_update_does_not_create_status_history(): void
    {
        $admin = $this->admin();
        $cook = $this->designation('Cook');
        $supervisor = $this->designation('Supervisor');
        $employee = Employee::create([
            'name' => 'Promoted employee',
            'designation' => $cook->name,
            'designation_id' => $cook->id,
            'joining_date' => '2026-01-01',
            'employment_status' => Employee::STATUS_ACTIVE,
        ]);

        $this->actingAs($admin, 'sanctum')->putJson("/api/admin/employees/{$employee->id}", [
            'name' => 'Promoted employee',
            'designation_id' => $supervisor->id,
            'joining_date' => '2026-01-01',
        ])->assertOk()
            ->assertJsonPath('data.designation', 'Supervisor')
            ->assertJsonPath('data.designationId', $supervisor->id);

        $this->assertSame(0, $employee->statusHistories()->count());
    }

    public function test_history_endpoint_returns_lifecycle_rows(): void
    {
        $admin = $this->admin();
        $employee = Employee::create([
            'name' => 'History employee',
            'designation' => 'Delivery Executive',
            'joining_date' => '2026-01-01',
            'employment_status' => Employee::STATUS_TERMINATED,
        ]);
        EmployeeStatusHistory::create([
            'employee_id' => $employee->id,
            'status' => Employee::STATUS_TERMINATED,
            'effective_date' => '2026-09-30',
            'reason' => 'Policy violation',
        ]);

        $this->actingAs($admin, 'sanctum')->getJson("/api/admin/employees/{$employee->id}/history")
            ->assertOk()
            ->assertJsonPath('data.0.status', Employee::STATUS_TERMINATED)
            ->assertJsonPath('data.0.reason', 'Policy violation');
    }

    public function test_non_admin_cannot_manage_employee_profiles(): void
    {
        $employee = Employee::create([
            'name' => 'Restricted employee',
            'designation' => 'Cook',
            'joining_date' => '2026-01-01',
        ]);

        $this->actingAs(User::factory()->create(['phone' => '9876543330']), 'sanctum')
            ->getJson('/api/admin/employees')
            ->assertForbidden();

        $this->actingAs(User::factory()->create(['phone' => '9876543331']), 'sanctum')
            ->getJson("/api/admin/employees/{$employee->id}")
            ->assertForbidden();
    }

    public function test_arbitrary_and_inactive_designations_are_rejected(): void
    {
        $admin = $this->admin();
        $active = $this->designation('Cook');
        $inactive = \App\Models\Designation::create([
            'name' => 'Retired role',
            'code' => 'RETIRED_ROLE',
            'is_active' => false,
        ]);

        $this->actingAs($admin, 'sanctum')->getJson('/api/admin/designations?is_active=true')
            ->assertOk()
            ->assertJsonFragment(['id' => $active->id])
            ->assertJsonMissing(['id' => $inactive->id]);

        $this->actingAs($admin, 'sanctum')->postJson('/api/admin/employees', [
            'name' => 'Free text role',
            'designation' => 'Made up role',
            'joining_date' => '2026-11-01',
        ])->assertStatus(422)->assertJsonValidationErrors('designation_id');

        $this->actingAs($admin, 'sanctum')->postJson('/api/admin/employees', [
            'name' => 'Inactive role',
            'designation_id' => $inactive->id,
            'joining_date' => '2026-11-01',
        ])->assertStatus(422)->assertJsonValidationErrors('designation_id');
    }

    public function test_active_toggle_saves_status_and_appends_history(): void
    {
        $admin = $this->admin();
        $designation = $this->designation('Cook');

        $created = $this->actingAs($admin, 'sanctum')->postJson('/api/admin/employees', [
            'name' => 'Toggle employee',
            'designation_id' => $designation->id,
            'joining_date' => '2026-01-01',
        ])->assertCreated()->json('data');

        $this->actingAs($admin, 'sanctum')->putJson("/api/admin/employees/{$created['id']}", [
            'name' => 'Toggle employee',
            'designation_id' => $designation->id,
            'joining_date' => '2026-01-01',
            'employment_status' => Employee::STATUS_RESIGNED,
        ])->assertOk()->assertJsonPath('data.employmentStatus', Employee::STATUS_RESIGNED);

        $employee = Employee::findOrFail($created['id']);
        $this->assertSame(Employee::STATUS_RESIGNED, $employee->employment_status);
        $this->assertSame(2, $employee->statusHistories()->count());
        $this->assertSame(
            Employee::STATUS_RESIGNED,
            $employee->statusHistories()->orderByDesc('id')->first()->status
        );
        $this->assertNotNull($employee->designation_id);

        $this->actingAs($admin, 'sanctum')->putJson("/api/admin/employees/{$created['id']}", [
            'name' => 'Toggle employee',
            'designation_id' => $designation->id,
            'joining_date' => '2026-01-01',
            'employment_status' => Employee::STATUS_ACTIVE,
        ])->assertOk()->assertJsonPath('data.employmentStatus', Employee::STATUS_ACTIVE);

        $this->assertSame(3, $employee->statusHistories()->count());
    }

    public function test_existing_inactive_designation_assignment_is_preserved(): void
    {
        $admin = $this->admin();
        $designation = $this->designation('Cook');

        $created = $this->actingAs($admin, 'sanctum')->postJson('/api/admin/employees', [
            'name' => 'Existing role employee',
            'designation_id' => $designation->id,
            'joining_date' => '2026-01-01',
        ])->assertCreated()->json('data');

        $designation->update(['is_active' => false]);

        $this->actingAs($admin, 'sanctum')->putJson("/api/admin/employees/{$created['id']}", [
            'name' => 'Existing role employee (updated)',
            'designation_id' => $designation->id,
            'joining_date' => '2026-01-01',
        ])->assertOk()
            ->assertJsonPath('data.designationId', $designation->id)
            ->assertJsonPath('data.designation', 'Cook');

        $this->assertSame($designation->id, Employee::findOrFail($created['id'])->designation_id);
    }
}
