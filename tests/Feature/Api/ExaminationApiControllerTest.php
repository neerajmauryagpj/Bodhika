<?php

namespace Tests\Feature\Api;

use App\Models\Exam;
use App\Models\GradeScale;
use App\Models\Guardian;
use App\Models\Mark;
use App\Models\School;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Staff;
use App\Models\Student;
use App\Models\Subject;
use App\Models\Timetable;
use App\Models\User;
use App\Services\GradingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class ExaminationApiControllerTest extends TestCase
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

    private function subject(School $school, SchoolClass $class, string $name, int $fullMarks = 100): Subject
    {
        return Subject::create([
            'school_id' => $school->id,
            'class_id' => $class->id,
            'name' => $name,
            'type' => 'theory',
            'full_marks' => $fullMarks,
            'pass_marks' => 33,
        ]);
    }

    private function exam(School $school, SchoolClass $class, string $name, string $status = 'published'): Exam
    {
        return Exam::create([
            'school_id' => $school->id,
            'class_id' => $class->id,
            'name' => $name,
            'type' => 'mid_term',
            'start_date' => '2026-03-01',
            'end_date' => '2026-03-07',
            'status' => $status,
        ]);
    }

    private function student(
        School $school,
        SchoolClass $class,
        ?Section $section,
        string $firstName,
        ?int $userId = null,
        ?int $guardianId = null,
    ): Student {
        return Student::create([
            'school_id' => $school->id,
            'user_id' => $userId,
            'class_id' => $class->id,
            'section_id' => $section?->id,
            'guardian_id' => $guardianId,
            'first_name' => $firstName,
            'last_name' => 'Learner',
            'status' => 'active',
        ]);
    }

    public function test_student_receives_only_published_results_for_the_linked_student(): void
    {
        $school = $this->school('School One');
        $otherSchool = $this->school('School Two');
        $user = $this->authenticateForSchool($school, 'student');
        $class = $this->schoolClass($school, 'Grade One');
        $student = $this->student($school, $class, null, 'Amina', $user->id);
        $subject = $this->subject($school, $class, 'Mathematics');
        $published = $this->exam($school, $class, 'Mid Term', 'published');
        $draft = $this->exam($school, $class, 'Upcoming Exam', 'draft');
        Mark::create([
            'school_id' => $school->id,
            'exam_id' => $published->id,
            'student_id' => $student->id,
            'subject_id' => $subject->id,
            'marks_obtained' => 82,
            'grade' => 'A+',
            'gpa' => 5,
        ]);
        Mark::create([
            'school_id' => $school->id,
            'exam_id' => $draft->id,
            'student_id' => $student->id,
            'subject_id' => $subject->id,
            'marks_obtained' => 95,
            'grade' => 'A+',
            'gpa' => 5,
        ]);

        $otherClass = $this->schoolClass($otherSchool, 'Foreign Grade');
        $foreignStudent = $this->student($otherSchool, $otherClass, null, 'Foreign');
        $foreignSubject = $this->subject($otherSchool, $otherClass, 'Foreign Subject');
        $foreignExam = $this->exam($otherSchool, $otherClass, 'Foreign Exam');
        Mark::create([
            'school_id' => $otherSchool->id,
            'exam_id' => $foreignExam->id,
            'student_id' => $foreignStudent->id,
            'subject_id' => $foreignSubject->id,
            'marks_obtained' => 90,
            'grade' => 'A+',
            'gpa' => 5,
        ]);

        $this->getJson('/api/v1/student/results')
            ->assertOk()
            ->assertJsonPath('data.linked', true)
            ->assertJsonPath('data.student.id', $student->id)
            ->assertJsonCount(1, 'data.exams')
            ->assertJsonPath('data.exams.0.id', $published->id)
            ->assertJsonPath('data.exams.0.summary.marks_obtained', 82)
            ->assertJsonPath('data.exams.0.summary.percentage', 82)
            ->assertJsonPath('data.exams.0.subjects.0.grade', 'A+')
            ->assertJsonMissing(['name' => 'Upcoming Exam'])
            ->assertJsonMissing(['name' => 'Foreign Exam']);
    }

    public function test_parent_results_include_only_linked_children_and_published_exams(): void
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
        $subject = $this->subject($school, $class, 'Science');
        $published = $this->exam($school, $class, 'Published Exam');
        Mark::create([
            'school_id' => $school->id,
            'exam_id' => $published->id,
            'student_id' => $child->id,
            'subject_id' => $subject->id,
            'marks_obtained' => 75,
            'grade' => 'A',
            'gpa' => 4,
        ]);

        $otherGuardian = Guardian::create([
            'school_id' => $otherSchool->id,
            'name' => 'Other Parent',
            'relation' => 'Father',
        ]);
        $foreignClass = $this->schoolClass($otherSchool, 'Foreign Grade');
        $foreignChild = $this->student($otherSchool, $foreignClass, null, 'Foreign Child', null, $otherGuardian->id);
        $crossLinkedChild = $this->student($otherSchool, $foreignClass, null, 'Cross-linked Child', null, $guardian->id);

        $this->getJson('/api/v1/parent/results')
            ->assertOk()
            ->assertJsonPath('data.linked', true)
            ->assertJsonCount(1, 'data.children')
            ->assertJsonPath('data.children.0.id', $child->id)
            ->assertJsonPath('data.children.0.exams.0.id', $published->id)
            ->assertJsonMissing(['full_name' => 'Foreign Child'])
            ->assertJsonMissing(['full_name' => 'Cross-linked Child']);
    }

    public function test_teacher_marks_are_limited_to_assigned_subjects_and_sections(): void
    {
        $school = $this->school('School One');
        $teacher = $this->authenticateForSchool($school, 'teacher', [
            'exams.view',
            'marks.view',
            'marks.entry',
        ]);
        $staff = Staff::create([
            'school_id' => $school->id,
            'user_id' => $teacher->id,
            'first_name' => 'Taylor',
            'gender' => 'other',
            'status' => 'active',
        ]);
        $class = $this->schoolClass($school, 'Grade Three');
        $sectionA = Section::create(['school_id' => $school->id, 'class_id' => $class->id, 'name' => 'A']);
        $sectionB = Section::create(['school_id' => $school->id, 'class_id' => $class->id, 'name' => 'B']);
        $studentA = $this->student($school, $class, $sectionA, 'Student A');
        $this->student($school, $class, $sectionB, 'Student B');
        $subjectA = $this->subject($school, $class, 'Mathematics');
        $subjectB = $this->subject($school, $class, 'Science');
        $exam = $this->exam($school, $class, 'Mid Term', 'draft');
        Timetable::create([
            'school_id' => $school->id,
            'class_id' => $class->id,
            'section_id' => $sectionA->id,
            'subject_id' => $subjectA->id,
            'teacher_id' => $staff->id,
            'day_of_week' => 'monday',
            'start_time' => '08:00',
            'end_time' => '08:45',
        ]);
        foreach (GradingService::defaultScales() as $scale) {
            GradeScale::create($scale + ['school_id' => $school->id]);
        }

        $this->getJson("/api/v1/school/exams/{$exam->id}/marks")
            ->assertOk()
            ->assertJsonPath('data.can_enter', true)
            ->assertJsonCount(1, 'data.subjects')
            ->assertJsonPath('data.subjects.0.id', $subjectA->id)
            ->assertJsonCount(1, 'data.students')
            ->assertJsonPath('data.students.0.id', $studentA->id);

        $this->getJson("/api/v1/school/exams/{$exam->id}/marks?section_id={$sectionB->id}")
            ->assertForbidden();

        $this->putJson("/api/v1/school/exams/{$exam->id}/marks", [
            'section_id' => $sectionA->id,
            'marks' => [[
                'student_id' => $studentA->id,
                'subject_id' => $subjectA->id,
                'marks_obtained' => 82,
                'is_absent' => false,
            ]],
        ])
            ->assertOk()
            ->assertJsonPath('data.saved_count', 1);

        $this->assertDatabaseHas('marks', [
            'school_id' => $school->id,
            'exam_id' => $exam->id,
            'student_id' => $studentA->id,
            'subject_id' => $subjectA->id,
            'grade' => 'A+',
        ]);

        $this->putJson("/api/v1/school/exams/{$exam->id}/marks", [
            'section_id' => $sectionA->id,
            'marks' => [[
                'student_id' => $studentA->id,
                'subject_id' => $subjectB->id,
                'marks_obtained' => 80,
            ]],
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('marks.0.subject_id');
    }

    public function test_marks_review_and_entry_require_their_permissions(): void
    {
        $school = $this->school('School One');
        $user = $this->authenticateForSchool($school, 'principal', ['exams.view']);
        $class = $this->schoolClass($school, 'Grade Four');
        $exam = $this->exam($school, $class, 'Term Exam');

        $this->getJson('/api/v1/school/exams')
            ->assertOk();
        $this->getJson("/api/v1/school/exams/{$exam->id}/marks")
            ->assertForbidden();
        $this->putJson("/api/v1/school/exams/{$exam->id}/marks", ['marks' => []])
            ->assertForbidden();

        $this->assertSame($school->id, $user->school_id);
    }

    public function test_school_admin_can_create_update_and_soft_delete_same_school_exams(): void
    {
        $school = $this->school('School One');
        $otherSchool = $this->school('School Two');
        $this->authenticateForSchool($school, 'school-admin', [
            'exams.view',
            'exams.create',
            'exams.edit',
            'exams.delete',
        ]);
        $class = $this->schoolClass($school, 'Grade Five');
        $anotherClass = $this->schoolClass($school, 'Grade Six');
        $foreignClass = $this->schoolClass($otherSchool, 'Foreign Grade');

        $create = $this->postJson('/api/v1/school/exams', [
            'name' => 'Quarterly Exam',
            'type' => 'mid_term',
            'class_id' => $class->id,
            'start_date' => '2026-09-01',
            'end_date' => '2026-09-07',
            'status' => 'draft',
            'description' => 'First term examination',
            'school_id' => $otherSchool->id,
        ])
            ->assertCreated()
            ->assertJsonPath('data.name', 'Quarterly Exam')
            ->assertJsonPath('data.class.id', $class->id);

        $examId = $create->json('data.id');
        $this->assertDatabaseHas('exams', [
            'id' => $examId,
            'school_id' => $school->id,
            'class_id' => $class->id,
        ]);
        $this->assertDatabaseMissing('exams', [
            'id' => $examId,
            'school_id' => $otherSchool->id,
        ]);

        $this->putJson("/api/v1/school/exams/{$examId}", [
            'name' => 'Updated Quarterly Exam',
            'type' => 'final',
            'class_id' => $class->id,
            'start_date' => '2026-09-02',
            'end_date' => '2026-09-08',
            'status' => 'published',
            'description' => null,
        ])
            ->assertOk()
            ->assertJsonPath('data.name', 'Updated Quarterly Exam')
            ->assertJsonPath('data.status', 'published');

        $this->postJson('/api/v1/school/exams', [
            'name' => 'Foreign Class Exam',
            'type' => 'final',
            'class_id' => $foreignClass->id,
            'status' => 'draft',
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('class_id');

        $subject = $this->subject($school, $class, 'Mathematics');
        $student = $this->student($school, $class, null, 'Student');
        Mark::create([
            'school_id' => $school->id,
            'exam_id' => $examId,
            'student_id' => $student->id,
            'subject_id' => $subject->id,
            'marks_obtained' => 80,
            'grade' => 'A+',
            'gpa' => 5,
        ]);

        $this->putJson("/api/v1/school/exams/{$examId}", [
            'name' => 'Updated Quarterly Exam',
            'type' => 'final',
            'class_id' => $anotherClass->id,
            'start_date' => '2026-09-02',
            'end_date' => '2026-09-08',
            'status' => 'published',
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('class_id');

        $this->deleteJson("/api/v1/school/exams/{$examId}")
            ->assertOk()
            ->assertJsonPath('data.id', $examId);
        $this->assertSoftDeleted('exams', ['id' => $examId]);

        $this->getJson("/api/v1/school/exams/{$examId}")
            ->assertNotFound();
    }

    public function test_exam_mutations_require_the_matching_permission_and_school_scope(): void
    {
        $school = $this->school('School One');
        $otherSchool = $this->school('School Two');
        $class = $this->schoolClass($school, 'Grade Seven');
        $foreignClass = $this->schoolClass($otherSchool, 'Foreign Grade');
        $exam = $this->exam($school, $class, 'Protected Exam');

        $this->authenticateForSchool($school, 'principal', ['exams.view']);

        $this->postJson('/api/v1/school/exams', [
            'name' => 'New Exam',
            'type' => 'final',
            'class_id' => $class->id,
            'status' => 'draft',
        ])->assertForbidden();

        $this->putJson("/api/v1/school/exams/{$exam->id}", [
            'name' => 'Updated Exam',
            'type' => 'final',
            'class_id' => $class->id,
            'status' => 'draft',
        ])->assertForbidden();

        $this->deleteJson("/api/v1/school/exams/{$exam->id}")
            ->assertForbidden();

        $this->authenticateForSchool($school, 'school-admin', [
            'exams.view',
            'exams.edit',
            'exams.delete',
        ]);

        $this->putJson("/api/v1/school/exams/{$exam->id}", [
            'name' => 'Invalid Foreign Class',
            'type' => 'final',
            'class_id' => $foreignClass->id,
            'status' => 'draft',
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('class_id');

        $this->deleteJson('/api/v1/school/exams/' . $this->exam($otherSchool, $foreignClass, 'Foreign Exam')->id)
            ->assertNotFound();
    }

    public function test_exam_list_includes_school_scoped_status_counts_independent_of_list_filters(): void
    {
        $school = $this->school('School One');
        $otherSchool = $this->school('School Two');
        $this->authenticateForSchool($school, 'principal', ['exams.view']);
        $class = $this->schoolClass($school, 'Grade Eight');
        $this->exam($school, $class, 'Draft One', 'draft');
        $this->exam($school, $class, 'Draft Two', 'draft');
        $this->exam($school, $class, 'Published One', 'published');
        $this->exam($school, $class, 'Completed One', 'completed');
        $foreignClass = $this->schoolClass($otherSchool, 'Foreign Grade');
        $this->exam($otherSchool, $foreignClass, 'Foreign Draft', 'draft');

        $this->getJson('/api/v1/school/exams?status=published')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('stats.total', 4)
            ->assertJsonPath('stats.draft', 2)
            ->assertJsonPath('stats.published', 1)
            ->assertJsonPath('stats.completed', 1);
    }
}
