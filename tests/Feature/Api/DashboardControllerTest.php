<?php

namespace Tests\Feature\Api;

use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class DashboardControllerTest extends TestCase
{
    use RefreshDatabase;

    private function school(): School
    {
        return School::create([
            'name' => 'Test Academy',
            'slug' => 'test-academy',
            'status' => 'active',
        ]);
    }

    public function test_school_admin_receives_school_summary(): void
    {
        $school = $this->school();
        SchoolClass::create([
            'school_id' => $school->id,
            'name' => 'Grade 7',
            'numeric_name' => '7',
            'status' => 'active',
        ]);
        Role::create(['name' => 'school-admin', 'guard_name' => 'web']);
        Role::create(['name' => 'teacher', 'guard_name' => 'web']);
        $user = User::factory()->create([
            'school_id' => $school->id,
            'status' => 'active',
        ]);
        $user->assignRole('school-admin');

        Sanctum::actingAs($user, ['mobile:*']);

        $this->getJson('/api/v1/dashboard')
            ->assertOk()
            ->assertJsonPath('data.role', 'school-admin')
            ->assertJsonPath('data.metrics.2.label', 'Classes')
            ->assertJsonPath('data.metrics.2.value', 1)
            ->assertJsonPath('data.metrics.3.label', 'Fees Dues')
            ->assertJsonStructure([
                'data' => [
                    'role',
                    'metrics' => [['label', 'value']],
                ],
            ]);
    }

    public function test_student_dashboard_resolves_only_linked_student(): void
    {
        $school = $this->school();
        $class = SchoolClass::create([
            'school_id' => $school->id,
            'name' => 'Grade 8',
            'numeric_name' => '8',
            'status' => 'active',
        ]);

        Role::create(['name' => 'student', 'guard_name' => 'web']);
        $user = User::factory()->create([
            'school_id' => $school->id,
            'status' => 'active',
        ]);
        $user->assignRole('student');

        $student = Student::create([
            'school_id' => $school->id,
            'user_id' => $user->id,
            'class_id' => $class->id,
            'admission_no' => 'STU-001',
            'first_name' => 'Real',
            'last_name' => 'Student',
            'status' => 'active',
        ]);

        Sanctum::actingAs($user, ['mobile:*']);

        $this->getJson('/api/v1/dashboard')
            ->assertOk()
            ->assertJsonPath('data.role', 'student')
            ->assertJsonPath('data.linked', true)
            ->assertJsonPath('data.student.id', $student->id);
    }

    public function test_account_without_school_context_is_denied(): void
    {
        Role::create(['name' => 'student', 'guard_name' => 'web']);
        $user = User::factory()->create([
            'school_id' => null,
            'status' => 'active',
        ]);
        $user->assignRole('student');

        Sanctum::actingAs($user, ['mobile:*']);

        $this->getJson('/api/v1/dashboard')
            ->assertForbidden();
    }

    public function test_dashboard_requires_authentication(): void
    {
        $this->getJson('/api/v1/dashboard')
            ->assertUnauthorized();
    }
}
