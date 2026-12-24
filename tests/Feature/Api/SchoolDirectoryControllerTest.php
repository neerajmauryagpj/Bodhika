<?php

namespace Tests\Feature\Api;

use App\Models\Department;
use App\Models\Designation;
use App\Models\Guardian;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Staff;
use App\Models\Student;
use App\Models\Subject;
use App\Models\Timetable;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class SchoolDirectoryControllerTest extends TestCase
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

    private function authenticateForSchool(
        School $school,
        string $roleName,
        array $permissionNames = [],
    ): User {
        $role = Role::firstOrCreate(['name' => $roleName, 'guard_name' => 'web']);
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

    private function schoolClass(School $school, string $name): SchoolClass
    {
        return SchoolClass::create([
            'school_id' => $school->id,
            'name' => $name,
        ]);
    }

    private function student(
        School $school,
        SchoolClass $class,
        ?Section $section,
        string $firstName,
        ?int $guardianId = null,
    ): Student {
        return Student::create([
            'school_id' => $school->id,
            'class_id' => $class->id,
            'section_id' => $section?->id,
            'guardian_id' => $guardianId,
            'first_name' => $firstName,
            'last_name' => 'Learner',
            'phone' => '555-0101',
            'email' => 'learner@example.test',
        ]);
    }

    public function test_student_directory_is_school_scoped_and_details_are_permission_filtered(): void
    {
        $school = $this->school('School One');
        $otherSchool = $this->school('School Two');
        $class = $this->schoolClass($school, 'Grade One');
        $section = Section::create([
            'school_id' => $school->id,
            'class_id' => $class->id,
            'name' => 'A',
        ]);
        $guardian = Guardian::create([
            'school_id' => $school->id,
            'name' => 'Parent One',
            'relation' => 'Mother',
            'phone' => '555-0199',
        ]);
        $student = $this->student($school, $class, $section, 'Amina', $guardian->id);
        $inactiveStudent = $this->student($school, $class, $section, 'Bea');
        $inactiveStudent->forceFill([
            'status' => 'inactive',
            'created_at' => now()->addSecond(),
        ])->save();

        $foreignClass = $this->schoolClass($otherSchool, 'Foreign Grade');
        $foreignStudent = $this->student($otherSchool, $foreignClass, null, 'Foreign');
        $this->authenticateForSchool($school, 'principal', ['students.view']);

        $this->getJson('/api/v1/school/students?per_page=1')
            ->assertOk()
            ->assertJsonPath('meta.total', 2)
            ->assertJsonPath('meta.per_page', 1)
            ->assertJsonPath('data.0.id', $inactiveStudent->id)
            ->assertJsonPath('data.0.full_name', 'Bea Learner')
            ->assertJsonMissingPath('data.0.phone');

        $this->getJson('/api/v1/school/students?search=Amina&status=active&class_id=' . $class->id . '&section_id=' . $section->id)
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.id', $student->id);
        $this->getJson('/api/v1/school/students/' . $student->id)
            ->assertOk()
            ->assertJsonPath('data.full_name', 'Amina Learner')
            ->assertJsonMissingPath('data.phone')
            ->assertJsonMissingPath('data.guardian');

        $this->getJson('/api/v1/school/students/' . $foreignStudent->id)->assertNotFound();
        $this->getJson('/api/v1/school/students?class_id=' . $foreignClass->id)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('class_id');

        $this->authenticateForSchool($school, 'school-admin', ['students.view', 'students.edit']);
        $this->getJson('/api/v1/school/students/' . $student->id)
            ->assertOk()
            ->assertJsonPath('data.phone', '555-0101')
            ->assertJsonPath('data.guardian.name', 'Parent One')
            ->assertJsonPath('data.guardian.phone', '555-0199');
    }

    public function test_school_admin_can_create_update_and_soft_delete_students(): void
    {
        $school = $this->school('School One');
        $otherSchool = $this->school('School Two');
        $class = $this->schoolClass($school, 'Grade Three');
        $section = Section::create([
            'school_id' => $school->id,
            'class_id' => $class->id,
            'name' => 'A',
        ]);
        $this->authenticateForSchool($school, 'school-admin', [
            'students.view',
            'students.create',
            'students.edit',
            'students.delete',
        ]);

        $payload = [
            'school_id' => $otherSchool->id,
            'first_name' => 'Ravi',
            'last_name' => 'Learner',
            'gender' => 'male',
            'category' => 'general',
            'status' => 'active',
            'class_id' => $class->id,
            'section_id' => $section->id,
            'guardian' => [
                'name' => 'Guardian One',
                'relation' => 'Father',
                'phone' => '555-0101',
            ],
        ];
        $created = $this->postJson('/api/v1/school/students', $payload)
            ->assertCreated()
            ->assertJsonPath('data.full_name', 'Ravi Learner')
            ->assertJsonPath('data.guardian.name', 'Guardian One');
        $studentId = $created->json('data.id');

        $this->assertDatabaseHas('students', [
            'id' => $studentId,
            'school_id' => $school->id,
        ]);
        $this->assertDatabaseMissing('students', [
            'id' => $studentId,
            'school_id' => $otherSchool->id,
        ]);

        $payload['first_name'] = 'Ravi Updated';
        $payload['guardian']['name'] = 'Guardian Updated';
        $this->putJson('/api/v1/school/students/' . $studentId, $payload)
            ->assertOk()
            ->assertJsonPath('data.full_name', 'Ravi Updated Learner')
            ->assertJsonPath('data.guardian.name', 'Guardian Updated');

        $this->deleteJson('/api/v1/school/students/' . $studentId)
            ->assertOk()
            ->assertJsonPath('data', null);
        $this->assertSoftDeleted('students', ['id' => $studentId]);
        $this->getJson('/api/v1/school/students/' . $studentId)->assertNotFound();
    }

    public function test_student_write_actions_require_permissions_and_reject_foreign_relationships(): void
    {
        $school = $this->school('School One');
        $otherSchool = $this->school('School Two');
        $foreignClass = $this->schoolClass($otherSchool, 'Foreign Grade');
        $this->authenticateForSchool($school, 'principal', ['students.view']);
        $payload = [
            'first_name' => 'Unauthorized',
            'gender' => 'male',
            'category' => 'general',
            'status' => 'active',
            'class_id' => $foreignClass->id,
            'guardian' => [
                'name' => 'Guardian',
                'relation' => 'Mother',
            ],
        ];

        $this->postJson('/api/v1/school/students', $payload)->assertForbidden();

        $this->authenticateForSchool($school, 'school-admin', ['students.create']);
        $this->postJson('/api/v1/school/students', $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('class_id');

        $ownedClass = $this->schoolClass($school, 'Grade One');
        $payload['class_id'] = $ownedClass->id;
        $payload['guardian']['user_id'] = 9999;
        $this->postJson('/api/v1/school/students', $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('guardian');
    }

    public function test_teacher_directory_is_restricted_to_timetable_assigned_sections(): void
    {
        $school = $this->school('School One');
        $teacher = $this->authenticateForSchool($school, 'teacher', ['students.view']);
        $staff = Staff::create([
            'school_id' => $school->id,
            'user_id' => $teacher->id,
            'first_name' => 'Taylor',
            'gender' => 'other',
        ]);
        $class = $this->schoolClass($school, 'Grade Two');
        $assignedSection = Section::create([
            'school_id' => $school->id,
            'class_id' => $class->id,
            'name' => 'A',
        ]);
        $unassignedSection = Section::create([
            'school_id' => $school->id,
            'class_id' => $class->id,
            'name' => 'B',
        ]);
        $assignedStudent = $this->student($school, $class, $assignedSection, 'Assigned');
        $unassignedStudent = $this->student($school, $class, $unassignedSection, 'Unassigned');
        $subject = Subject::create([
            'school_id' => $school->id,
            'class_id' => $class->id,
            'name' => 'Mathematics',
            'type' => 'theory',
        ]);
        Timetable::create([
            'school_id' => $school->id,
            'class_id' => $class->id,
            'section_id' => $assignedSection->id,
            'subject_id' => $subject->id,
            'teacher_id' => $staff->id,
            'day_of_week' => 'monday',
            'start_time' => '08:00',
            'end_time' => '09:00',
        ]);

        $this->getJson('/api/v1/school/students')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.id', $assignedStudent->id);

        $this->getJson('/api/v1/school/students/' . $assignedStudent->id)->assertOk();
        $this->getJson('/api/v1/school/students/' . $unassignedStudent->id)->assertNotFound();

        $this->authenticateForSchool($school, 'teacher', ['students.view']);
        $this->getJson('/api/v1/school/students')
            ->assertOk()
            ->assertJsonPath('meta.total', 0);

        $this->authenticateForSchool($school, 'teacher', ['students.view', 'students.create']);
        $this->postJson('/api/v1/school/students', [
            'first_name' => 'Unassigned',
            'gender' => 'male',
            'category' => 'general',
            'status' => 'active',
            'class_id' => $class->id,
            'section_id' => $assignedSection->id,
            'guardian' => [
                'name' => 'Guardian',
                'relation' => 'Mother',
            ],
        ])->assertForbidden();
    }

    public function test_staff_directory_scopes_school_and_filters_personal_and_payroll_fields_by_permission(): void
    {
        $school = $this->school('School One');
        $otherSchool = $this->school('School Two');
        $department = Department::create([
            'school_id' => $school->id,
            'name' => 'Academic',
        ]);
        $designation = Designation::create([
            'school_id' => $school->id,
            'department_id' => $department->id,
            'name' => 'Teacher',
        ]);
        $staff = Staff::create([
            'school_id' => $school->id,
            'department_id' => $department->id,
            'designation_id' => $designation->id,
            'first_name' => 'Morgan',
            'last_name' => 'Teacher',
            'gender' => 'female',
            'phone' => '555-0123',
            'salary_type' => 'fixed',
            'salary' => 42000,
        ]);
        $foreignStaff = Staff::create([
            'school_id' => $otherSchool->id,
            'first_name' => 'Foreign',
            'gender' => 'male',
        ]);

        $this->authenticateForSchool($school, 'school-admin', ['staff.view', 'staff.edit', 'payroll.view']);
        $this->getJson('/api/v1/school/staff?department_id=' . $department->id . '&status=active')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.id', $staff->id)
            ->assertJsonMissingPath('data.0.phone')
            ->assertJsonMissingPath('data.0.salary');
        $this->getJson('/api/v1/school/staff/' . $staff->id)
            ->assertOk()
            ->assertJsonPath('data.phone', '555-0123')
            ->assertJsonPath('data.salary_type', 'fixed')
            ->assertJsonPath('data.salary', '42000.00');
        $this->getJson('/api/v1/school/staff/' . $foreignStaff->id)->assertNotFound();

        $this->authenticateForSchool($school, 'principal', ['staff.view']);
        $this->getJson('/api/v1/school/staff/' . $staff->id)
            ->assertOk()
            ->assertJsonMissingPath('data.phone')
            ->assertJsonMissingPath('data.salary');

        $this->authenticateForSchool($school, 'accountant', []);
        $this->getJson('/api/v1/school/staff')->assertForbidden();
    }

    public function test_school_admin_can_create_update_and_soft_delete_staff_and_load_form_options(): void
    {
        $school = $this->school('School One');
        $otherSchool = $this->school('School Two');
        $department = Department::create([
            'school_id' => $school->id,
            'name' => 'Science',
        ]);
        $foreignDepartment = Department::create([
            'school_id' => $otherSchool->id,
            'name' => 'Foreign Department',
        ]);
        $designation = Designation::create([
            'school_id' => $school->id,
            'department_id' => $department->id,
            'name' => 'Lab Teacher',
        ]);
        Designation::create([
            'school_id' => $otherSchool->id,
            'department_id' => $foreignDepartment->id,
            'name' => 'Foreign Designation',
        ]);
        $this->authenticateForSchool($school, 'school-admin', [
            'staff.view',
            'staff.create',
            'staff.edit',
            'staff.delete',
            'payroll.view',
        ]);

        $this->getJson('/api/v1/school/departments')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.name', 'Science');
        $this->getJson('/api/v1/school/designations?department_id=' . $department->id)
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.name', 'Lab Teacher');
        $this->getJson('/api/v1/school/designations?department_id=' . $foreignDepartment->id)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('department_id');

        $payload = [
            'first_name' => 'Sam',
            'last_name' => 'Teacher',
            'gender' => 'female',
            'department_id' => $department->id,
            'designation_id' => $designation->id,
            'salary_type' => 'fixed',
            'salary' => 32000,
            'status' => 'active',
        ];
        $created = $this->postJson('/api/v1/school/staff', $payload)
            ->assertCreated()
            ->assertJsonPath('data.full_name', 'Sam Teacher')
            ->assertJsonPath('data.department.name', 'Science')
            ->assertJsonPath('data.salary', '32000.00');
        $staffId = $created->json('data.id');

        $payload['first_name'] = 'Samantha';
        $payload['salary'] = 34000;
        $this->putJson('/api/v1/school/staff/' . $staffId, $payload)
            ->assertOk()
            ->assertJsonPath('data.full_name', 'Samantha Teacher')
            ->assertJsonPath('data.salary', '34000.00');

        $this->deleteJson('/api/v1/school/staff/' . $staffId)
            ->assertOk()
            ->assertJsonPath('data', null);
        $this->assertSoftDeleted('staff', ['id' => $staffId]);
        $this->getJson('/api/v1/school/staff/' . $staffId)->assertNotFound();
    }

    public function test_staff_salary_writes_require_payroll_permission(): void
    {
        $school = $this->school('School One');
        $this->authenticateForSchool($school, 'teacher', ['staff.create', 'staff.edit']);

        $created = $this->postJson('/api/v1/school/staff', [
            'first_name' => 'Alex',
            'gender' => 'other',
            'status' => 'active',
        ])
            ->assertCreated()
            ->assertJsonMissingPath('data.salary');
        $staffId = $created->json('data.id');

        $this->postJson('/api/v1/school/staff', [
            'first_name' => 'Alex',
            'gender' => 'other',
            'status' => 'active',
            'salary_type' => 'fixed',
            'salary' => 1000,
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['salary_type', 'salary']);

        $this->putJson('/api/v1/school/staff/' . $staffId, [
            'first_name' => 'Alex',
            'gender' => 'other',
            'status' => 'active',
            'salary_type' => 'fixed',
            'salary' => 1000,
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['salary_type', 'salary']);
    }
}
