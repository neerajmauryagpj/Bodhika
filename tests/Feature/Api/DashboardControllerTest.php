<?php

namespace Tests\Feature\Api;

use App\Models\Attendance;
use App\Models\AdmissionInquiry;
use App\Models\FeeCategory;
use App\Models\FeePayment;
use App\Models\FeeStructure;
use App\Models\Homework;
use App\Models\HomeworkSubmission;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Staff;
use App\Models\Student;
use App\Models\Subject;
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
        $class = SchoolClass::create([
            'school_id' => $school->id,
            'name' => 'Grade 7',
            'numeric_name' => '7',
            'status' => 'active',
        ]);
        $student = Student::create([
            'school_id' => $school->id,
            'class_id' => $class->id,
            'admission_no' => 'STU-001',
            'first_name' => 'First',
            'status' => 'active',
        ]);
        $absentStudent = Student::create([
            'school_id' => $school->id,
            'class_id' => $class->id,
            'admission_no' => 'STU-002',
            'first_name' => 'Second',
            'status' => 'active',
        ]);
        $leaveStudent = Student::create([
            'school_id' => $school->id,
            'class_id' => $class->id,
            'admission_no' => 'STU-003',
            'first_name' => 'Third',
            'status' => 'active',
        ]);
        $staff = Staff::create([
            'school_id' => $school->id,
            'first_name' => 'Active',
            'gender' => 'other',
            'status' => 'active',
        ]);
        Attendance::create([
            'school_id' => $school->id,
            'date' => now()->toDateString(),
            'attendable_type' => Student::class,
            'attendable_id' => $student->id,
            'status' => 'present',
        ]);
        Attendance::create([
            'school_id' => $school->id,
            'date' => now()->toDateString(),
            'attendable_type' => Student::class,
            'attendable_id' => $absentStudent->id,
            'status' => 'absent',
        ]);
        Attendance::create([
            'school_id' => $school->id,
            'date' => now()->toDateString(),
            'attendable_type' => Student::class,
            'attendable_id' => $leaveStudent->id,
            'status' => 'leave',
        ]);
        Attendance::create([
            'school_id' => $school->id,
            'date' => now()->toDateString(),
            'attendable_type' => Staff::class,
            'attendable_id' => $staff->id,
            'status' => 'present',
        ]);
        $subject = Subject::create([
            'school_id' => $school->id,
            'class_id' => $class->id,
            'name' => 'Mathematics',
        ]);
        $homework = Homework::create([
            'school_id' => $school->id,
            'class_id' => $class->id,
            'subject_id' => $subject->id,
            'title' => 'Practice',
            'due_date' => now()->addDay()->toDateString(),
            'is_active' => true,
        ]);
        Homework::create([
            'school_id' => $school->id,
            'class_id' => $class->id,
            'subject_id' => $subject->id,
            'title' => 'Overdue practice',
            'due_date' => now()->subDay()->toDateString(),
            'is_active' => true,
        ]);
        HomeworkSubmission::create([
            'school_id' => $school->id,
            'homework_id' => $homework->id,
            'student_id' => $student->id,
            'status' => 'submitted',
        ]);
        AdmissionInquiry::create([
            'school_id' => $school->id,
            'student_name' => 'Admitted Applicant',
            'class_interested' => 'Grade 7',
            'guardian_name' => 'Guardian',
            'guardian_phone' => '10000001',
            'status' => 'admitted',
        ]);
        AdmissionInquiry::create([
            'school_id' => $school->id,
            'student_name' => 'New Applicant',
            'class_interested' => 'Grade 7',
            'guardian_name' => 'Guardian',
            'guardian_phone' => '10000002',
            'status' => 'new',
        ]);
        $category = FeeCategory::create([
            'school_id' => $school->id,
            'name' => 'Tuition',
            'type' => 'tuition',
            'is_active' => true,
        ]);
        $structure = FeeStructure::create([
            'school_id' => $school->id,
            'class_id' => $class->id,
            'fee_category_id' => $category->id,
            'academic_year' => '2026-2027',
            'amount' => 100,
            'frequency' => 'monthly',
            'is_active' => true,
        ]);
        FeePayment::create([
            'school_id' => $school->id,
            'student_id' => $student->id,
            'fee_structure_id' => $structure->id,
            'amount_due' => 100,
            'amount_paid' => 40,
            'payment_date' => now()->toDateString(),
            'status' => 'partial',
        ]);
        Role::create(['name' => 'school-admin', 'guard_name' => 'web']);
        $user = User::factory()->create([
            'school_id' => $school->id,
            'status' => 'active',
        ]);
        $user->assignRole('school-admin');

        Sanctum::actingAs($user, ['mobile:*']);

        $this->getJson('/api/v1/dashboard')
            ->assertOk()
            ->assertJsonPath('data.role', 'school-admin')
            ->assertJsonPath('data.metrics.0.label', 'Total Students')
            ->assertJsonPath('data.metrics.0.value', 3)
            ->assertJsonPath('data.metrics.1.label', 'Active Staff')
            ->assertJsonPath('data.metrics.1.value', 1)
            ->assertJsonPath('data.metrics.2.label', 'Today Attendance')
            ->assertJsonPath('data.metrics.2.value', '33.3%')
            ->assertJsonPath('data.metrics.3.label', 'This Month Fees')
            ->assertJsonPath('data.metrics.3.value', '40.00')
            ->assertJsonPath('data.metrics.4.label', 'Outstanding Fees')
            ->assertJsonPath('data.metrics.4.value', '60.00')
            ->assertJsonPath('data.metrics.5.label', 'Homework Pending')
            ->assertJsonPath('data.metrics.5.value', 1)
            ->assertJsonStructure([
                'data' => [
                    'role',
                    'metrics' => [['label', 'value']],
                    'charts' => [
                        'student_attendance' => ['present', 'absent', 'late', 'leave'],
                        'fee_comparison' => [['label', 'collection', 'outstanding']],
                        'class_distribution' => [['label', 'count']],
                        'staff_attendance' => [['label', 'present', 'absent', 'late']],
                        'admission_analytics' => [['label', 'inquiries', 'admitted']],
                        'homework_completion' => ['assigned', 'submitted', 'pending', 'overdue'],
                    ],
                ],
            ])
            ->assertJsonPath('data.charts.student_attendance.present', 1)
            ->assertJsonPath('data.charts.student_attendance.absent', 1)
            ->assertJsonPath('data.charts.student_attendance.leave', 1)
            ->assertJsonPath('data.charts.fee_comparison.5.collection', 40)
            ->assertJsonPath('data.charts.fee_comparison.5.outstanding', 60)
            ->assertJsonPath('data.charts.class_distribution.0.count', 3)
            ->assertJsonPath('data.charts.staff_attendance.6.present', 1)
            ->assertJsonPath('data.charts.admission_analytics.5.inquiries', 2)
            ->assertJsonPath('data.charts.admission_analytics.5.admitted', 1)
            ->assertJsonPath('data.charts.homework_completion.assigned', 6)
            ->assertJsonPath('data.charts.homework_completion.submitted', 1)
            ->assertJsonPath('data.charts.homework_completion.pending', 2)
            ->assertJsonPath('data.charts.homework_completion.overdue', 3);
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
