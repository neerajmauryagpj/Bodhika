<?php

namespace Tests\Feature\Api;

use App\Models\Guardian;
use App\Models\Homework;
use App\Models\LessonPlan;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Staff;
use App\Models\Student;
use App\Models\Subject;
use App\Models\Syllabus;
use App\Models\Timetable;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class LearningManagementApiControllerTest extends TestCase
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

    private function authenticateForSchool(School $school, string $roleName, array $permissionNames = []): User
    {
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
        return SchoolClass::create(['school_id' => $school->id, 'name' => $name]);
    }

    private function subject(School $school, SchoolClass $class, string $name): Subject
    {
        return Subject::create([
            'school_id' => $school->id,
            'class_id' => $class->id,
            'name' => $name,
            'type' => 'theory',
            'full_marks' => 100,
            'pass_marks' => 33,
        ]);
    }

    private function staff(School $school, User $user, string $name): Staff
    {
        return Staff::create([
            'school_id' => $school->id,
            'user_id' => $user->id,
            'first_name' => $name,
            'gender' => 'other',
            'status' => 'active',
        ]);
    }

    private function assignTeacher(
        School $school,
        SchoolClass $class,
        Subject $subject,
        Staff $staff,
        ?Section $section = null,
        string $day = 'monday',
    ): Timetable {
        return Timetable::create([
            'school_id' => $school->id,
            'class_id' => $class->id,
            'section_id' => $section?->id,
            'subject_id' => $subject->id,
            'teacher_id' => $staff->id,
            'day_of_week' => $day,
            'start_time' => '08:00',
            'end_time' => '08:45',
        ]);
    }

    public function test_teacher_learning_access_is_school_assignment_and_owner_scoped(): void
    {
        $school = $this->school('School One');
        $otherSchool = $this->school('School Two');
        $teacher = $this->authenticateForSchool($school, 'teacher', [
            'homework.view',
            'homework.create',
            'lessons.view',
            'lessons.create',
            'syllabus.view',
        ]);
        $staff = $this->staff($school, $teacher, 'Assigned Teacher');
        $otherStaffUser = User::factory()->create(['school_id' => $school->id, 'status' => 'active']);
        $otherStaff = $this->staff($school, $otherStaffUser, 'Other Teacher');
        $class = $this->schoolClass($school, 'Grade One');
        $subject = $this->subject($school, $class, 'Mathematics');
        $unassignedClass = $this->schoolClass($school, 'Grade Two');
        $unassignedSubject = $this->subject($school, $unassignedClass, 'Science');
        $foreignClass = $this->schoolClass($otherSchool, 'Foreign Grade');
        $foreignSubject = $this->subject($otherSchool, $foreignClass, 'Foreign Subject');
        $this->assignTeacher($school, $class, $subject, $staff);

        $assignedHomework = Homework::create([
            'school_id' => $school->id,
            'class_id' => $class->id,
            'subject_id' => $subject->id,
            'teacher_id' => $staff->id,
            'title' => 'Assigned work',
            'due_date' => '2026-06-15',
            'is_active' => true,
        ]);
        $otherTeacherHomework = Homework::create([
            'school_id' => $school->id,
            'class_id' => $class->id,
            'subject_id' => $subject->id,
            'teacher_id' => $otherStaff->id,
            'title' => 'Other teacher work',
            'due_date' => '2026-06-15',
            'is_active' => true,
        ]);
        Homework::create([
            'school_id' => $school->id,
            'class_id' => $unassignedClass->id,
            'subject_id' => $unassignedSubject->id,
            'teacher_id' => $staff->id,
            'title' => 'Unassigned work',
            'due_date' => '2026-06-15',
            'is_active' => true,
        ]);

        $this->getJson('/api/v1/school/homework')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.id', $assignedHomework->id)
            ->assertJsonMissing(['title' => 'Other teacher work'])
            ->assertJsonMissing(['title' => 'Unassigned work']);

        $this->getJson("/api/v1/school/homework/{$assignedHomework->id}")->assertOk();
        $this->getJson("/api/v1/school/homework/{$otherTeacherHomework->id}")->assertForbidden();

        $this->postJson('/api/v1/school/homework', [
            'class_id' => $unassignedClass->id,
            'subject_id' => $unassignedSubject->id,
            'title' => 'Out of assignment',
            'due_date' => '2026-06-15',
        ])->assertForbidden();

        $this->postJson('/api/v1/school/homework', [
            'class_id' => $foreignClass->id,
            'subject_id' => $foreignSubject->id,
            'title' => 'Foreign school work',
            'due_date' => '2026-06-15',
        ])->assertUnprocessable();

        $created = $this->postJson('/api/v1/school/homework', [
            'class_id' => $class->id,
            'subject_id' => $subject->id,
            'teacher_id' => $otherStaff->id,
            'title' => 'Created by assigned teacher',
            'due_date' => '2026-06-15',
        ])->assertCreated()
            ->assertJsonPath('data.teacher.id', $staff->id);

        $this->putJson("/api/v1/school/homework/{$created->json('data.id')}", [
            'class_id' => $class->id,
            'subject_id' => $subject->id,
            'teacher_id' => $otherStaff->id,
            'title' => 'Updated by assigned teacher',
            'due_date' => '2026-06-16',
            'is_active' => true,
        ])->assertOk()
            ->assertJsonPath('data.teacher.id', $staff->id)
            ->assertJsonPath('data.title', 'Updated by assigned teacher');
    }

    public function test_teacher_cannot_create_class_wide_learning_content_for_only_one_section(): void
    {
        $school = $this->school('Sectioned School');
        $teacher = $this->authenticateForSchool($school, 'teacher', [
            'homework.view',
            'homework.create',
            'lessons.view',
            'lessons.create',
            'syllabus.view',
        ]);
        $staff = $this->staff($school, $teacher, 'Section Teacher');
        $class = $this->schoolClass($school, 'Grade Three');
        $sectionA = Section::create(['school_id' => $school->id, 'class_id' => $class->id, 'name' => 'A']);
        Section::create(['school_id' => $school->id, 'class_id' => $class->id, 'name' => 'B']);
        $subject = $this->subject($school, $class, 'English');
        $this->assignTeacher($school, $class, $subject, $staff, $sectionA);

        $this->getJson('/api/v1/school/learning/options')
            ->assertOk()
            ->assertJsonCount(0, 'data.subjects');
        $this->postJson('/api/v1/school/homework', [
            'class_id' => $class->id,
            'subject_id' => $subject->id,
            'title' => 'Section-only assignment',
            'due_date' => '2026-06-15',
        ])->assertForbidden();
    }

    public function test_teacher_submits_owned_lesson_plan_and_principal_reviews_submissions(): void
    {
        $school = $this->school('Lesson Plan School');
        $teacher = $this->authenticateForSchool($school, 'teacher', [
            'lessons.view',
            'lessons.create',
        ]);
        $staff = $this->staff($school, $teacher, 'Plan Teacher');
        $class = $this->schoolClass($school, 'Grade Two');
        $subject = $this->subject($school, $class, 'Science');
        $this->assignTeacher($school, $class, $subject, $staff);

        $response = $this->postJson('/api/v1/school/lesson-plans', [
            'class_id' => $class->id,
            'subject_id' => $subject->id,
            'title' => 'Weekly science plan',
            'week_start' => '2026-06-08',
            'objectives' => 'Understand the topic.',
            'action' => 'submit',
        ])->assertCreated()
            ->assertJsonPath('data.status', 'submitted')
            ->assertJsonPath('data.teacher.id', $staff->id);
        $lessonPlanId = $response->json('data.id');

        $this->putJson("/api/v1/school/lesson-plans/{$lessonPlanId}", [
            'class_id' => $class->id,
            'subject_id' => $subject->id,
            'title' => 'Changed after submission',
            'week_start' => '2026-06-08',
            'action' => 'draft',
        ])->assertUnprocessable();

        $principal = $this->authenticateForSchool($school, 'principal', [
            'lessons.view',
            'lessons.approve',
        ]);
        $this->putJson("/api/v1/school/lesson-plans/{$lessonPlanId}/review", [
            'decision' => 'approved',
            'reviewer_feedback' => 'Looks ready to teach.',
        ])->assertOk()
            ->assertJsonPath('data.status', 'approved')
            ->assertJsonPath('data.reviewer_feedback', 'Looks ready to teach.')
            ->assertJsonPath('data.reviewer.id', $principal->id);

        $this->assertDatabaseHas('lesson_plans', [
            'id' => $lessonPlanId,
            'status' => 'approved',
            'reviewed_by' => $principal->id,
        ]);
    }

    public function test_learning_writes_require_the_matching_permissions(): void
    {
        $school = $this->school('Read Only School');
        $this->authenticateForSchool($school, 'principal', [
            'homework.view',
            'lessons.view',
            'syllabus.view',
        ]);

        $this->getJson('/api/v1/school/homework')->assertOk();
        $this->postJson('/api/v1/school/homework')->assertForbidden();
        $this->postJson('/api/v1/school/lesson-plans')->assertForbidden();
        $this->postJson('/api/v1/school/syllabi')->assertForbidden();
    }

    public function test_parent_only_receives_linked_child_learning_and_approved_lesson_plans(): void
    {
        $school = $this->school('Family School');
        $otherSchool = $this->school('Other Family School');
        $parent = $this->authenticateForSchool($school, 'parent');
        $guardian = Guardian::create([
            'school_id' => $school->id,
            'user_id' => $parent->id,
            'name' => 'Parent',
            'relation' => 'Mother',
        ]);
        $class = $this->schoolClass($school, 'Grade Four');
        $subject = $this->subject($school, $class, 'History');
        $child = Student::create([
            'school_id' => $school->id,
            'class_id' => $class->id,
            'guardian_id' => $guardian->id,
            'first_name' => 'Linked',
            'last_name' => 'Child',
            'status' => 'active',
        ]);
        $otherGuardian = Guardian::create([
            'school_id' => $school->id,
            'name' => 'Other Parent',
            'relation' => 'Father',
        ]);
        $otherClass = $this->schoolClass($school, 'Grade Five');
        $otherSubject = $this->subject($school, $otherClass, 'Geography');
        Student::create([
            'school_id' => $school->id,
            'class_id' => $otherClass->id,
            'guardian_id' => $otherGuardian->id,
            'first_name' => 'Unlinked',
            'last_name' => 'Child',
            'status' => 'active',
        ]);
        $foreignClass = $this->schoolClass($otherSchool, 'Foreign Grade');
        $foreignSubject = $this->subject($otherSchool, $foreignClass, 'Foreign Subject');
        Student::create([
            'school_id' => $otherSchool->id,
            'class_id' => $foreignClass->id,
            'guardian_id' => $guardian->id,
            'first_name' => 'Cross',
            'last_name' => 'Linked',
            'status' => 'active',
        ]);

        $homework = Homework::create([
            'school_id' => $school->id,
            'class_id' => $class->id,
            'subject_id' => $subject->id,
            'title' => 'Visible assignment',
            'due_date' => '2026-06-15',
            'is_active' => true,
        ]);
        Homework::create([
            'school_id' => $school->id,
            'class_id' => $class->id,
            'subject_id' => $subject->id,
            'title' => 'Hidden assignment',
            'due_date' => '2026-06-15',
            'is_active' => false,
        ]);
        Homework::create([
            'school_id' => $school->id,
            'class_id' => $otherClass->id,
            'subject_id' => $otherSubject->id,
            'title' => 'Other child assignment',
            'due_date' => '2026-06-15',
            'is_active' => true,
        ]);
        $approvedPlan = LessonPlan::create([
            'school_id' => $school->id,
            'class_id' => $class->id,
            'subject_id' => $subject->id,
            'title' => 'Approved plan',
            'week_start' => '2026-06-08',
            'status' => 'approved',
        ]);
        LessonPlan::create([
            'school_id' => $school->id,
            'class_id' => $class->id,
            'subject_id' => $subject->id,
            'title' => 'Pending plan',
            'week_start' => '2026-06-15',
            'status' => 'submitted',
        ]);
        $syllabus = Syllabus::create([
            'school_id' => $school->id,
            'class_id' => $class->id,
            'subject_id' => $subject->id,
            'academic_year' => '2026-2027',
            'title' => 'History syllabus',
            'topics' => [['title' => 'Topic One', 'covered' => true]],
        ]);

        $this->getJson('/api/v1/parent/learning')
            ->assertOk()
            ->assertJsonPath('data.linked', true)
            ->assertJsonCount(1, 'data.children')
            ->assertJsonPath('data.children.0.id', $child->id)
            ->assertJsonPath('data.children.0.homework.0.id', $homework->id)
            ->assertJsonCount(1, 'data.children.0.homework')
            ->assertJsonPath('data.children.0.lesson_plans.0.id', $approvedPlan->id)
            ->assertJsonCount(1, 'data.children.0.lesson_plans')
            ->assertJsonPath('data.children.0.syllabi.0.id', $syllabus->id)
            ->assertJsonMissing(['full_name' => 'Cross Linked'])
            ->assertJsonMissing(['title' => 'Pending plan'])
            ->assertJsonMissing(['title' => 'Other child assignment']);
    }

    public function test_syllabus_uploads_are_private_validated_and_progress_is_server_calculated(): void
    {
        Storage::fake('local');
        $school = $this->school('Syllabus School');
        $this->authenticateForSchool($school, 'school-admin', ['syllabus.manage', 'syllabus.view']);
        $class = $this->schoolClass($school, 'Grade Six');
        $subject = $this->subject($school, $class, 'Biology');

        $response = $this->post('/api/v1/school/syllabi', [
            'class_id' => $class->id,
            'subject_id' => $subject->id,
            'academic_year' => '2026-2027',
            'title' => 'Biology syllabus',
            'topics' => [
                ['title' => 'Cell structure', 'covered' => true],
                ['title' => 'Genetics', 'covered' => false],
            ],
            'file' => UploadedFile::fake()->create('biology.pdf', 4, 'application/pdf'),
        ], ['Accept' => 'application/json']);

        $response->assertCreated()
            ->assertJsonPath('data.completion_percent', 50);
        $this->assertArrayNotHasKey('file', $response->json('data'));
        $this->assertNotNull($response->json('data.file_url'));

        $syllabus = Syllabus::firstOrFail();
        Storage::disk('local')->assertExists($syllabus->file);
        $this->get($response->json('data.file_url'))->assertOk();

        $this->postJson('/api/v1/school/syllabi', [
            'class_id' => $class->id,
            'subject_id' => $subject->id,
            'academic_year' => '2026-2027',
            'title' => 'Invalid syllabus',
            'topics' => [],
            'file' => UploadedFile::fake()->create('syllabus.txt', 1, 'text/plain'),
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['file']);
    }
}
