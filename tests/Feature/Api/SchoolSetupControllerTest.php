<?php

namespace Tests\Feature\Api;

use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class SchoolSetupControllerTest extends TestCase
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

    private function authenticateForSchool(School $school, string $roleName = 'school-admin'): User
    {
        $role = Role::firstOrCreate(['name' => $roleName, 'guard_name' => 'web']);
        $permissionNames = $roleName === 'principal'
            ? ['school-setup.view']
            : ($roleName === 'school-admin'
                ? [
                    'school-setup.view',
                    'school-setup.create',
                    'school-setup.edit',
                    'school-setup.delete',
                ]
                : []);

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

    public function test_admin_can_create_and_list_only_own_school_classes_with_pagination(): void
    {
        $school = $this->school('School One');
        $otherSchool = $this->school('School Two');
        $user = $this->authenticateForSchool($school);
        SchoolClass::create([
            'school_id' => $otherSchool->id,
            'name' => 'Other School Class',
        ]);

        $this->postJson('/api/v1/school/classes', [
            'name' => 'Grade 1',
            'numeric_name' => 1,
            'capacity' => 30,
            'school_id' => $otherSchool->id,
        ])
            ->assertCreated()
            ->assertJsonPath('data.name', 'Grade 1');

        $this->assertDatabaseHas('classes', [
            'name' => 'Grade 1',
            'school_id' => $user->school_id,
        ]);
        $this->assertDatabaseMissing('classes', [
            'name' => 'Grade 1',
            'school_id' => $otherSchool->id,
        ]);

        $this->getJson('/api/v1/school/classes?per_page=1')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('meta.per_page', 1)
            ->assertJsonPath('data.0.name', 'Grade 1');
    }

    public function test_other_school_records_are_hidden_and_foreign_class_relationships_rejected(): void
    {
        $school = $this->school('School One');
        $otherSchool = $this->school('School Two');
        $this->authenticateForSchool($school);
        $foreignClass = SchoolClass::create([
            'school_id' => $otherSchool->id,
            'name' => 'Foreign Class',
        ]);

        $this->getJson('/api/v1/school/classes/' . $foreignClass->id)
            ->assertNotFound();

        $this->postJson('/api/v1/school/sections', [
            'class_id' => $foreignClass->id,
            'name' => 'A',
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('class_id');
    }

    public function test_principal_can_read_but_cannot_create_or_edit_school_setup(): void
    {
        $school = $this->school('School One');
        $class = SchoolClass::create([
            'school_id' => $school->id,
            'name' => 'Grade 2',
        ]);
        $this->authenticateForSchool($school, 'principal');

        $this->getJson('/api/v1/school/classes')
            ->assertOk()
            ->assertJsonPath('data.0.name', 'Grade 2');

        $this->postJson('/api/v1/school/classes', ['name' => 'Grade 3'])
            ->assertForbidden();
        $this->putJson('/api/v1/school/classes/' . $class->id, ['name' => 'Updated'])
            ->assertForbidden();
    }

    public function test_unapproved_roles_cannot_read_or_manage_school_setup(): void
    {
        $school = $this->school('School One');
        $this->authenticateForSchool($school, 'teacher');

        $this->getJson('/api/v1/school/classes')->assertForbidden();
        $this->postJson('/api/v1/school/classes', ['name' => 'Grade 1'])
            ->assertForbidden();

        $this->authenticateForSchool($school, 'super-admin');
        $this->getJson('/api/v1/school/classes')->assertForbidden();
        $this->postJson('/api/v1/school/classes', ['name' => 'Grade 2'])
            ->assertForbidden();
    }

    public function test_unique_name_validation_ignores_soft_deleted_records_but_rejects_active_duplicates(): void
    {
        $school = $this->school('School One');
        $this->authenticateForSchool($school);
        $class = SchoolClass::create([
            'school_id' => $school->id,
            'name' => 'Grade 4',
        ]);
        $class->delete();

        $this->postJson('/api/v1/school/classes', ['name' => 'Grade 4'])
            ->assertCreated()
            ->assertJsonPath('data.name', 'Grade 4');

        $this->postJson('/api/v1/school/classes', ['name' => 'Grade 4'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('name');
    }

    public function test_class_delete_is_rejected_while_sections_depend_on_it(): void
    {
        $school = $this->school('School One');
        $this->authenticateForSchool($school);
        $class = SchoolClass::create([
            'school_id' => $school->id,
            'name' => 'Grade 5',
        ]);
        Section::create([
            'school_id' => $school->id,
            'class_id' => $class->id,
            'name' => 'A',
        ]);

        $this->deleteJson('/api/v1/school/classes/' . $class->id)
            ->assertStatus(409)
            ->assertJsonPath(
                'message',
                'This record cannot be deleted while other school records depend on it.'
            );

        $this->assertDatabaseHas('classes', [
            'id' => $class->id,
            'deleted_at' => null,
        ]);
    }

    public function test_sections_and_subjects_can_be_filtered_by_class(): void
    {
        $school = $this->school('School One');
        $this->authenticateForSchool($school);
        $firstClass = SchoolClass::create([
            'school_id' => $school->id,
            'name' => 'Grade 6',
        ]);
        $secondClass = SchoolClass::create([
            'school_id' => $school->id,
            'name' => 'Grade 7',
        ]);
        Section::create([
            'school_id' => $school->id,
            'class_id' => $firstClass->id,
            'name' => 'A',
        ]);
        Section::create([
            'school_id' => $school->id,
            'class_id' => $secondClass->id,
            'name' => 'B',
        ]);

        $this->getJson('/api/v1/school/sections?class_id=' . $firstClass->id)
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.class_id', $firstClass->id);
    }

    public function test_subject_create_detail_and_duplicate_validation_use_existing_fields(): void
    {
        $school = $this->school('School One');
        $this->authenticateForSchool($school);
        $class = SchoolClass::create([
            'school_id' => $school->id,
            'name' => 'Grade 8',
        ]);
        $payload = [
            'class_id' => $class->id,
            'name' => 'Mathematics',
            'code' => 'MATH8',
            'type' => 'theory',
            'full_marks' => 100,
            'pass_marks' => 33,
        ];

        $created = $this->postJson('/api/v1/school/subjects', $payload)
            ->assertCreated()
            ->assertJsonPath('data.name', 'Mathematics')
            ->assertJsonPath('data.school_class.name', 'Grade 8');

        $subjectId = $created->json('data.id');
        $this->getJson('/api/v1/school/subjects/' . $subjectId)
            ->assertOk()
            ->assertJsonPath('data.code', 'MATH8')
            ->assertJsonPath('data.full_marks', 100);

        $this->postJson('/api/v1/school/subjects', $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['name', 'code']);
    }

    public function test_shift_end_time_cannot_precede_start_time_and_holiday_validation_is_preserved(): void
    {
        $school = $this->school('School One');
        $this->authenticateForSchool($school);

        $this->postJson('/api/v1/school/shifts', [
            'name' => 'Morning',
            'start_time' => '14:00',
            'end_time' => '08:00',
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('end_time');

        $this->postJson('/api/v1/school/shifts', [
            'name' => 'Morning',
            'start_time' => '08:00',
            'end_time' => '14:00',
        ])->assertCreated();

        $this->postJson('/api/v1/school/shifts', [
            'name' => 'Equal time range',
            'start_time' => '08:00',
            'end_time' => '08:00',
        ])->assertCreated();

        $this->postJson('/api/v1/school/shifts', [
            'name' => 'Morning',
            'start_time' => '09:00',
            'end_time' => '15:00',
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('name');

        $holiday = [
            'name' => 'School Foundation Day',
            'date' => '2027-01-15',
            'description' => 'Annual closure',
        ];
        $this->postJson('/api/v1/school/holidays', $holiday)
            ->assertCreated()
            ->assertJsonPath('data.date', '2027-01-15');

        $this->postJson('/api/v1/school/holidays', [
            'name' => 'Another holiday',
            'date' => '2027-01-15',
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('date');
    }
}
