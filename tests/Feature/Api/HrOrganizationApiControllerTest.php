<?php

namespace Tests\Feature\Api;

use App\Models\Department;
use App\Models\Designation;
use App\Models\School;
use App\Models\Staff;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class HrOrganizationApiControllerTest extends TestCase
{
    use RefreshDatabase;

    private function school(string $name): School
    {
        return School::create([
            'name' => $name,
            'slug' => str($name)->slug(),
            'status' => 'active',
        ]);
    }

    private function authenticateForSchool(School $school, array $permissionNames): User
    {
        $role = Role::firstOrCreate(['name' => 'school-admin', 'guard_name' => 'web']);
        $permissions = collect($permissionNames)->map(
            fn (string $name) => Permission::firstOrCreate(['name' => $name, 'guard_name' => 'web'])
        );
        $role->syncPermissions($permissions);

        $user = User::factory()->create([
            'school_id' => $school->id,
            'status' => 'active',
        ]);
        $user->assignRole($role);
        Sanctum::actingAs($user, ['mobile:*']);

        return $user;
    }

    public function test_admin_can_manage_departments_and_designations(): void
    {
        $school = $this->school('Organization School');
        $this->authenticateForSchool($school, [
            'staff.view',
            'staff.create',
            'staff.edit',
            'staff.delete',
        ]);

        $department = $this->postJson('/api/v1/school/departments', [
            'name' => 'Science',
            'code' => 'SCI',
            'description' => 'Science department',
        ])
            ->assertCreated()
            ->assertJsonPath('data.name', 'Science')
            ->assertJsonPath('data.code', 'SCI')
            ->json('data');

        $designation = $this->postJson('/api/v1/school/designations', [
            'department_id' => $department['id'],
            'name' => 'Lab Assistant',
            'description' => 'Supports laboratory sessions',
        ])
            ->assertCreated()
            ->assertJsonPath('data.department.id', $department['id'])
            ->json('data');

        $this->putJson("/api/v1/school/departments/{$department['id']}", [
            'name' => 'Science and Technology',
            'code' => 'ST',
            'description' => null,
        ])
            ->assertOk()
            ->assertJsonPath('data.name', 'Science and Technology');

        $this->putJson("/api/v1/school/designations/{$designation['id']}", [
            'department_id' => $department['id'],
            'name' => 'Senior Lab Assistant',
            'description' => null,
        ])
            ->assertOk()
            ->assertJsonPath('data.name', 'Senior Lab Assistant');

        $this->getJson('/api/v1/school/departments?per_page=10')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.name', 'Science and Technology')
            ->assertJsonPath('data.0.designations_count', 1)
            ->assertJsonPath('capabilities.can_create', true);

        $this->getJson("/api/v1/school/designations/{$designation['id']}")
            ->assertOk()
            ->assertJsonPath('data.name', 'Senior Lab Assistant')
            ->assertJsonPath('data.department.name', 'Science and Technology')
            ->assertJsonPath('data.capabilities.can_delete', true);
    }

    public function test_records_and_relationships_are_limited_to_the_authenticated_school(): void
    {
        $school = $this->school('Local School');
        $otherSchool = $this->school('Other School');
        $this->authenticateForSchool($school, [
            'staff.view',
            'staff.create',
            'staff.edit',
            'staff.delete',
        ]);
        $foreignDepartment = Department::create([
            'school_id' => $otherSchool->id,
            'name' => 'Foreign Department',
        ]);
        $foreignDesignation = Designation::create([
            'school_id' => $otherSchool->id,
            'department_id' => $foreignDepartment->id,
            'name' => 'Foreign Role',
        ]);

        $this->getJson("/api/v1/school/departments/{$foreignDepartment->id}")
            ->assertNotFound();
        $this->getJson("/api/v1/school/designations/{$foreignDesignation->id}")
            ->assertNotFound();
        $this->postJson('/api/v1/school/designations', [
            'department_id' => $foreignDepartment->id,
            'name' => 'Invalid Assignment',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['department_id']);

        $this->getJson('/api/v1/school/departments')
            ->assertOk()
            ->assertJsonPath('meta.total', 0);
    }

    public function test_deletion_is_blocked_while_staff_or_designations_reference_records(): void
    {
        $school = $this->school('Referenced Records School');
        $this->authenticateForSchool($school, [
            'staff.view',
            'staff.create',
            'staff.edit',
            'staff.delete',
        ]);
        $department = Department::create([
            'school_id' => $school->id,
            'name' => 'Operations',
        ]);
        $designation = Designation::create([
            'school_id' => $school->id,
            'department_id' => $department->id,
            'name' => 'Coordinator',
        ]);
        $otherDepartment = Department::create([
            'school_id' => $school->id,
            'name' => 'Support',
        ]);
        Staff::create([
            'school_id' => $school->id,
            'department_id' => $department->id,
            'designation_id' => $designation->id,
            'first_name' => 'Taylor',
            'gender' => 'other',
            'status' => 'active',
        ]);

        $this->putJson("/api/v1/school/designations/{$designation->id}", [
            'department_id' => $otherDepartment->id,
            'name' => 'Coordinator',
        ])
            ->assertStatus(409)
            ->assertJsonPath('message', 'The department cannot be changed while staff members are assigned to this designation.');

        $this->deleteJson("/api/v1/school/designations/{$designation->id}")
            ->assertStatus(409)
            ->assertJsonPath('message', 'This designation cannot be deleted while staff members are assigned to it.');
        $this->deleteJson("/api/v1/school/departments/{$department->id}")
            ->assertStatus(409)
            ->assertJsonPath('message', 'This department cannot be deleted while staff or designations are assigned to it.');

        $this->assertDatabaseHas('departments', ['id' => $department->id, 'deleted_at' => null]);
        $this->assertDatabaseHas('designations', ['id' => $designation->id, 'deleted_at' => null]);
    }

    public function test_staff_view_permission_does_not_grant_hr_setup_mutations(): void
    {
        $school = $this->school('Read Only School');
        $this->authenticateForSchool($school, ['staff.view']);

        $this->postJson('/api/v1/school/departments', ['name' => 'Restricted'])
            ->assertForbidden();
        $this->postJson('/api/v1/school/designations', ['name' => 'Restricted'])
            ->assertForbidden();
    }
}
