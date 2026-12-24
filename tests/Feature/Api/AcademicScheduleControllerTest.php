<?php

namespace Tests\Feature\Api;

use App\Models\Attendance;
use App\Models\Department;
use App\Models\Guardian;
use App\Models\Holiday;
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

class AcademicScheduleControllerTest extends TestCase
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
        string $name,
        ?int $userId = null,
        ?int $guardianId = null,
    ): Student {
        return Student::create([
            'school_id' => $school->id,
            'user_id' => $userId,
            'class_id' => $class->id,
            'section_id' => $section?->id,
            'guardian_id' => $guardianId,
            'first_name' => $name,
            'last_name' => 'Learner',
            'status' => 'active',
        ]);
    }

    private function timetable(
        School $school,
        SchoolClass $class,
        ?Section $section,
        Subject $subject,
        ?Staff $teacher,
        string $day = 'monday',
        string $startTime = '08:00',
    ): Timetable {
        return Timetable::create([
            'school_id' => $school->id,
            'class_id' => $class->id,
            'section_id' => $section?->id,
            'subject_id' => $subject->id,
            'teacher_id' => $teacher?->id,
            'day_of_week' => $day,
            'start_time' => $startTime,
            'end_time' => '08:45',
            'room' => 'Room 1',
        ]);
    }

    private function attendance(School $school, Student $student, string $date, string $status): Attendance
    {
        return Attendance::create([
            'school_id' => $school->id,
            'date' => $date,
            'attendable_type' => Student::class,
            'attendable_id' => $student->id,
            'status' => $status,
        ]);
    }

    public function test_student_gets_only_linked_timetable_and_six_month_attendance_with_holidays(): void
    {
        $school = $this->school('School One');
        $otherSchool = $this->school('School Two');
        $user = $this->authenticateForSchool($school, 'student');
        $class = $this->schoolClass($school, 'Grade One');
        $section = Section::create([
            'school_id' => $school->id,
            'class_id' => $class->id,
            'name' => 'A',
        ]);
        $student = $this->student($school, $class, $section, 'Amina', $user->id);
        $subject = Subject::create([
            'school_id' => $school->id,
            'class_id' => $class->id,
            'name' => 'Mathematics',
            'type' => 'theory',
        ]);
        $ownPeriod = $this->timetable($school, $class, $section, $subject, null);
        $otherClass = $this->schoolClass($otherSchool, 'Foreign Grade');
        $foreignSubject = Subject::create([
            'school_id' => $otherSchool->id,
            'class_id' => $otherClass->id,
            'name' => 'Foreign subject',
            'type' => 'theory',
        ]);
        $this->timetable($otherSchool, $otherClass, null, $foreignSubject, null);

        $today = today()->toDateString();
        $this->attendance($school, $student, $today, 'late');
        $this->attendance($otherSchool, $this->student($otherSchool, $otherClass, null, 'Foreign'), $today, 'absent');
        Holiday::create([
            'school_id' => $school->id,
            'name' => 'Founders Day',
            'date' => today()->copy()->subDay()->toDateString(),
        ]);

        $this->getJson('/api/v1/student/timetable')
            ->assertOk()
            ->assertJsonPath('data.linked', true)
            ->assertJsonPath('data.student.id', $student->id)
            ->assertJsonPath('data.days.0.periods.0.id', $ownPeriod->id)
            ->assertJsonCount(7, 'data.days');

        $this->getJson('/api/v1/student/attendance')
            ->assertOk()
            ->assertJsonPath('data.linked', true)
            ->assertJsonPath('data.months.0.total', 1)
            ->assertJsonPath('data.months.0.late', 1)
            ->assertJsonCount(6, 'data.months')
            ->assertJsonFragment(['date' => $today, 'status' => 'late'])
            ->assertJsonFragment([
                'date' => today()->copy()->subDay()->toDateString(),
                'status' => 'holiday',
                'holiday_names' => ['Founders Day'],
            ]);
    }

    public function test_parent_attendance_contains_only_linked_children_and_current_web_window(): void
    {
        $school = $this->school('School One');
        $otherSchool = $this->school('School Two');
        $parent = $this->authenticateForSchool($school, 'parent');
        $guardian = Guardian::create([
            'school_id' => $school->id,
            'user_id' => $parent->id,
            'name' => 'Parent One',
            'relation' => 'Mother',
        ]);
        $class = $this->schoolClass($school, 'Grade Two');
        $child = $this->student($school, $class, null, 'Child', null, $guardian->id);
        $otherClass = $this->schoolClass($otherSchool, 'Foreign Grade');
        $foreignChild = $this->student($otherSchool, $otherClass, null, 'Foreign Child');
        $this->attendance($school, $child, today()->toDateString(), 'present');
        $this->attendance($otherSchool, $foreignChild, today()->toDateString(), 'absent');

        $this->getJson('/api/v1/parent/attendance')
            ->assertOk()
            ->assertJsonPath('data.linked', true)
            ->assertJsonPath('data.children.0.id', $child->id)
            ->assertJsonPath('data.children.0.months.0.present', 1)
            ->assertJsonCount(3, 'data.children.0.months')
            ->assertJsonMissing(['full_name' => 'Foreign Child']);
    }

    public function test_teacher_timetable_and_attendance_are_limited_to_assigned_sections(): void
    {
        $school = $this->school('School One');
        $teacher = $this->authenticateForSchool($school, 'teacher', [
            'timetable.view',
            'attendance.view',
            'attendance.mark',
        ]);
        $staff = Staff::create([
            'school_id' => $school->id,
            'user_id' => $teacher->id,
            'first_name' => 'Taylor',
            'gender' => 'other',
        ]);
        $class = $this->schoolClass($school, 'Grade Three');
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
            'name' => 'Science',
            'type' => 'theory',
        ]);
        $period = $this->timetable($school, $class, $assignedSection, $subject, $staff);

        $this->getJson('/api/v1/teacher/timetable?teacher_id=999999')
            ->assertOk()
            ->assertJsonPath('data.days.0.periods.0.id', $period->id)
            ->assertJsonPath('data.days.0.periods.0.class', 'Grade Three');

        $this->getJson('/api/v1/school/attendance?date=' . today()->toDateString() . '&class_id=' . $class->id)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('section_id');

        $this->getJson('/api/v1/school/attendance?date=' . today()->toDateString() . '&class_id=' . $class->id . '&section_id=' . $assignedSection->id)
            ->assertOk()
            ->assertJsonPath('data.students.0.id', $assignedStudent->id)
            ->assertJsonCount(1, 'data.students');

        $this->getJson('/api/v1/school/attendance?date=' . today()->toDateString() . '&class_id=' . $class->id . '&section_id=' . $unassignedSection->id)
            ->assertForbidden();

        $this->postJson('/api/v1/school/attendance', [
            'date' => today()->toDateString(),
            'class_id' => $class->id,
            'section_id' => $assignedSection->id,
            'records' => [
                ['student_id' => $assignedStudent->id, 'status' => 'leave', 'remarks' => 'Approved leave'],
            ],
        ])
            ->assertOk()
            ->assertJsonPath('data.saved_count', 1);
        $this->assertDatabaseHas('attendances', [
            'school_id' => $school->id,
            'attendable_type' => Student::class,
            'attendable_id' => $assignedStudent->id,
            'status' => 'leave',
            'remarks' => 'Approved leave',
        ]);

        $this->postJson('/api/v1/school/attendance', [
            'date' => today()->toDateString(),
            'class_id' => $class->id,
            'section_id' => $assignedSection->id,
            'records' => [
                ['student_id' => $unassignedStudent->id, 'status' => 'present'],
            ],
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('records.0.student_id');
    }

    public function test_school_admin_schedule_and_roster_are_school_scoped_and_permissions_are_enforced(): void
    {
        $school = $this->school('School One');
        $otherSchool = $this->school('School Two');
        $admin = $this->authenticateForSchool($school, 'school-admin', [
            'timetable.view',
            'attendance.view',
            'attendance.mark',
        ]);
        $class = $this->schoolClass($school, 'Grade Four');
        $student = $this->student($school, $class, null, 'Local');
        $otherClass = $this->schoolClass($otherSchool, 'Foreign Grade');
        $foreignStudent = $this->student($otherSchool, $otherClass, null, 'Foreign');
        $subject = Subject::create([
            'school_id' => $school->id,
            'class_id' => $class->id,
            'name' => 'English',
            'type' => 'theory',
        ]);
        $period = $this->timetable($school, $class, null, $subject, null);

        $this->getJson('/api/v1/school/timetable?class_id=' . $class->id)
            ->assertOk()
            ->assertJsonPath('data.days.0.periods.0.id', $period->id)
            ->assertJsonCount(1, 'data.classes');
        $this->getJson('/api/v1/school/timetable?class_id=' . $otherClass->id)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('class_id');

        $this->getJson('/api/v1/school/attendance?date=' . today()->toDateString() . '&class_id=' . $class->id)
            ->assertOk()
            ->assertJsonPath('data.students.0.id', $student->id)
            ->assertJsonCount(1, 'data.students');

        $this->postJson('/api/v1/school/attendance', [
            'date' => today()->toDateString(),
            'class_id' => $class->id,
            'records' => [
                ['student_id' => $foreignStudent->id, 'status' => 'present'],
            ],
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('records.0.student_id');

        $principal = $this->authenticateForSchool($school, 'principal', ['timetable.view', 'attendance.view']);
        $this->getJson('/api/v1/school/timetable')
            ->assertOk()
            ->assertJsonPath('data.can_manage', false);
        $this->postJson('/api/v1/school/attendance', [
            'date' => today()->toDateString(),
            'class_id' => $class->id,
            'records' => [
                ['student_id' => $student->id, 'status' => 'present'],
            ],
        ])->assertForbidden();
    }

    public function test_staff_attendance_roster_and_marking_are_school_scoped_and_permission_checked(): void
    {
        $school = $this->school('Staff Attendance School');
        $otherSchool = $this->school('Other Staff School');
        $department = Department::create([
            'school_id' => $school->id,
            'name' => 'Teaching',
        ]);
        $otherDepartment = Department::create([
            'school_id' => $otherSchool->id,
            'name' => 'Foreign Department',
        ]);
        $staff = Staff::create([
            'school_id' => $school->id,
            'department_id' => $department->id,
            'first_name' => 'Morgan',
            'last_name' => 'Staff',
            'gender' => 'other',
            'status' => 'active',
        ]);
        $anotherStaff = Staff::create([
            'school_id' => $school->id,
            'first_name' => 'Taylor',
            'last_name' => 'Staff',
            'gender' => 'other',
            'status' => 'active',
        ]);
        $foreignStaff = Staff::create([
            'school_id' => $otherSchool->id,
            'department_id' => $otherDepartment->id,
            'first_name' => 'Foreign',
            'last_name' => 'Staff',
            'gender' => 'other',
            'status' => 'active',
        ]);
        $date = '2026-11-18';
        Attendance::create([
            'school_id' => $school->id,
            'date' => $date,
            'attendable_type' => Staff::class,
            'attendable_id' => $staff->id,
            'status' => 'late',
            'remarks' => 'Arrived after assembly',
        ]);

        $this->authenticateForSchool($school, 'school-admin', [
            'attendance.view',
            'attendance.mark',
        ]);

        $this->getJson('/api/v1/school/attendance/staff?date=' . $date . '&department_id=' . $department->id)
            ->assertOk()
            ->assertJsonPath('data.can_mark', true)
            ->assertJsonPath('data.department_id', $department->id)
            ->assertJsonPath('data.staff.0.id', $staff->id)
            ->assertJsonPath('data.staff.0.attendance.status', 'late')
            ->assertJsonPath('data.staff.0.attendance.remarks', 'Arrived after assembly')
            ->assertJsonCount(1, 'data.staff');

        $this->getJson('/api/v1/school/attendance/staff?date=' . $date)
            ->assertOk()
            ->assertJsonCount(2, 'data.staff')
            ->assertJsonPath('data.staff.0.id', $staff->id)
            ->assertJsonPath('data.staff.1.id', $anotherStaff->id);

        $this->getJson('/api/v1/school/attendance/staff?department_id=' . $otherDepartment->id)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('department_id');

        $this->postJson('/api/v1/school/attendance/staff', [
            'date' => $date,
            'records' => [
                ['staff_id' => $staff->id, 'status' => 'present', 'remarks' => 'On time'],
                ['staff_id' => $anotherStaff->id, 'status' => 'half_day'],
            ],
        ])
            ->assertOk()
            ->assertJsonPath('data.saved_count', 2);

        $this->assertDatabaseHas('attendances', [
            'school_id' => $school->id,
            'attendable_type' => Staff::class,
            'attendable_id' => $staff->id,
            'status' => 'present',
            'remarks' => 'On time',
        ]);
        $this->assertDatabaseHas('attendances', [
            'school_id' => $school->id,
            'attendable_type' => Staff::class,
            'attendable_id' => $anotherStaff->id,
            'status' => 'half_day',
        ]);
        $this->assertDatabaseCount('attendances', 2);

        $this->postJson('/api/v1/school/attendance/staff', [
            'date' => $date,
            'records' => [
                ['staff_id' => $foreignStaff->id, 'status' => 'present'],
            ],
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('records.0.staff_id');

        $this->authenticateForSchool($school, 'principal', ['attendance.view']);
        $this->getJson('/api/v1/school/attendance/staff?date=' . $date)
            ->assertOk()
            ->assertJsonPath('data.can_mark', false);
        $this->postJson('/api/v1/school/attendance/staff', [
            'date' => $date,
            'records' => [
                ['staff_id' => $staff->id, 'status' => 'present'],
            ],
        ])->assertForbidden();
    }

    public function test_school_admin_can_manage_periods_and_view_teacher_schedules(): void
    {
        $school = $this->school('Timetable School');
        $admin = $this->authenticateForSchool($school, 'school-admin', [
            'timetable.view',
            'timetable.manage',
        ]);
        $class = $this->schoolClass($school, 'Grade Five');
        $section = Section::create([
            'school_id' => $school->id,
            'class_id' => $class->id,
            'name' => 'A',
        ]);
        $subject = Subject::create([
            'school_id' => $school->id,
            'class_id' => $class->id,
            'name' => 'Mathematics',
            'code' => 'MATH',
            'type' => 'theory',
        ]);
        $teacher = Staff::create([
            'school_id' => $school->id,
            'first_name' => 'Alex',
            'last_name' => 'Teacher',
            'gender' => 'other',
            'status' => 'active',
        ]);
        $payload = [
            'class_id' => $class->id,
            'section_id' => $section->id,
            'subject_id' => $subject->id,
            'teacher_id' => $teacher->id,
            'day_of_week' => 'monday',
            'start_time' => '08:00',
            'end_time' => '08:45',
            'room' => 'Room 12',
            'notes' => 'Bring workbook',
        ];

        $this->getJson('/api/v1/school/timetable?class_id=' . $class->id)
            ->assertOk()
            ->assertJsonPath('data.subjects.0.id', $subject->id)
            ->assertJsonPath('data.teachers.0.id', $teacher->id)
            ->assertJsonPath('data.can_manage', true);

        $this->getJson('/api/v1/school/timetable/teachers')
            ->assertOk()
            ->assertJsonPath('data.teachers.0.period_count', 0);

        $createResponse = $this->postJson('/api/v1/school/timetable', $payload)
            ->assertCreated()
            ->assertJsonPath('data.created', true);
        $periodId = $createResponse->json('data.id');

        $this->getJson('/api/v1/school/timetable/teachers/' . $teacher->id)
            ->assertOk()
            ->assertJsonPath('data.teacher.id', $teacher->id)
            ->assertJsonPath('data.teacher.period_count', 1)
            ->assertJsonPath('data.days.0.periods.0.subject', 'Mathematics')
            ->assertJsonPath('data.days.0.periods.0.class', 'Grade Five')
            ->assertJsonPath('data.days.0.periods.0.section', 'A');

        $this->postJson('/api/v1/school/timetable', [
            ...$payload,
            'room' => 'Room 13',
        ])
            ->assertOk()
            ->assertJsonPath('data.id', $periodId)
            ->assertJsonPath('data.created', false);
        $this->assertDatabaseHas('timetables', [
            'id' => $periodId,
            'room' => 'Room 13',
        ]);

        $this->putJson('/api/v1/school/timetable/' . $periodId, [
            ...$payload,
            'start_time' => '09:00',
            'end_time' => '09:45',
        ])
            ->assertOk()
            ->assertJsonPath('data.id', $periodId);
        $this->assertDatabaseHas('timetables', [
            'id' => $periodId,
            'start_time' => '09:00',
            'end_time' => '09:45',
        ]);

        $this->putJson('/api/v1/school/timetable/' . $periodId, [
            ...$payload,
            'start_time' => '09:00',
            'end_time' => '08:45',
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('end_time');

        $this->timetable($school, $class, $section, $subject, null, 'monday', '10:00');
        $this->putJson('/api/v1/school/timetable/' . $periodId, [
            ...$payload,
            'start_time' => '10:00',
            'end_time' => '10:45',
            'teacher_id' => null,
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('start_time');

        $anotherClass = $this->schoolClass($school, 'Grade Six');
        $anotherSubject = Subject::create([
            'school_id' => $school->id,
            'class_id' => $anotherClass->id,
            'name' => 'Science',
            'type' => 'theory',
        ]);
        $this->postJson('/api/v1/school/timetable', [
            ...$payload,
            'class_id' => $anotherClass->id,
            'subject_id' => $anotherSubject->id,
            'section_id' => null,
            'start_time' => '09:00',
            'end_time' => '09:45',
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('teacher_id');

        $this->deleteJson('/api/v1/school/timetable/' . $periodId)
            ->assertOk()
            ->assertJsonPath('data.id', $periodId);
        $this->assertDatabaseMissing('timetables', ['id' => $periodId]);

        $this->putJson('/api/v1/school/timetable/' . $periodId, $payload)
            ->assertNotFound();

        $this->assertTrue($admin->can('timetable.manage'));
    }

    public function test_timetable_writes_are_school_scoped_and_require_manage_permission(): void
    {
        $school = $this->school('Schedule Owner School');
        $otherSchool = $this->school('Other Schedule School');
        $class = $this->schoolClass($school, 'Grade Seven');
        $subject = Subject::create([
            'school_id' => $school->id,
            'class_id' => $class->id,
            'name' => 'History',
            'type' => 'theory',
        ]);
        $period = $this->timetable($school, $class, null, $subject, null);
        $teacher = Staff::create([
            'school_id' => $school->id,
            'first_name' => 'Foreign',
            'last_name' => 'Teacher',
            'gender' => 'other',
            'status' => 'active',
        ]);
        $period->update(['teacher_id' => $teacher->id]);

        $this->authenticateForSchool($school, 'principal', ['timetable.view']);
        $this->postJson('/api/v1/school/timetable', [
            'class_id' => $class->id,
            'subject_id' => $subject->id,
            'day_of_week' => 'monday',
            'start_time' => '09:00',
            'end_time' => '09:45',
        ])->assertForbidden();
        $this->deleteJson('/api/v1/school/timetable/' . $period->id)->assertForbidden();

        $this->authenticateForSchool($otherSchool, 'school-admin', [
            'timetable.view',
            'timetable.manage',
        ]);
        $this->putJson('/api/v1/school/timetable/' . $period->id, [
            'class_id' => $class->id,
            'subject_id' => $subject->id,
            'day_of_week' => 'monday',
            'start_time' => '09:00',
            'end_time' => '09:45',
        ])->assertNotFound();
        $this->deleteJson('/api/v1/school/timetable/' . $period->id)->assertNotFound();
        $this->getJson('/api/v1/school/timetable/teachers/' . $teacher->id)
            ->assertNotFound();
    }
}
