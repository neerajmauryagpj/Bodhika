<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Guardian;
use App\Models\Homework;
use App\Models\LessonPlan;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Staff;
use App\Models\Student;
use App\Models\Subject;
use App\Models\Syllabus;
use App\Models\Timetable;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class LearningManagementApiController extends Controller
{
    public function options(Request $request): JsonResponse
    {
        [$user, $schoolId] = $this->authorizeLearningOptions($request);
        $pairs = $user->hasRole('teacher') ? $this->teacherPairs($user, $schoolId) : null;

        $classes = SchoolClass::query()
            ->where('school_id', $schoolId)
            ->when($pairs !== null, fn (Builder $query) => $query->whereIn('id', $pairs->pluck('class_id')->unique()))
            ->orderBy('numeric_name')
            ->orderBy('name')
            ->get(['id', 'name']);
        $subjects = Subject::query()
            ->where('school_id', $schoolId)
            ->when(
                $pairs !== null,
                fn (Builder $query) => $this->scopeToTeacherPairs($query, $pairs),
            )
            ->orderBy('name')
            ->get(['id', 'class_id', 'name']);

        return response()->json([
            'data' => [
                'classes' => $classes->map(fn (SchoolClass $class): array => [
                    'id' => $class->id,
                    'name' => $class->name,
                ])->values(),
                'subjects' => $subjects->map(fn (Subject $subject): array => [
                    'id' => $subject->id,
                    'class_id' => $subject->class_id,
                    'name' => $subject->name,
                ])->values(),
                'teachers' => ! $user->hasRole('teacher') && ($user->can('homework.create') || $user->can('lessons.create'))
                    ? Staff::query()
                        ->where('school_id', $schoolId)
                        ->where('status', 'active')
                        ->orderBy('first_name')
                        ->orderBy('last_name')
                        ->get(['id', 'first_name', 'last_name'])
                        ->map(fn (Staff $teacher): array => [
                            'id' => $teacher->id,
                            'name' => $teacher->full_name,
                        ])->values()
                    : [],
                'capabilities' => $this->capabilities($user),
            ],
            'message' => 'Learning options loaded.',
        ]);
    }

    public function homework(Request $request): JsonResponse
    {
        [$user, $schoolId] = $this->authorizePermission($request, 'homework.view');
        $filters = $request->validate([
            'class_id' => ['sometimes', 'integer', Rule::exists('classes', 'id')->where('school_id', $schoolId)->whereNull('deleted_at')],
            'subject_id' => ['sometimes', 'integer', Rule::exists('subjects', 'id')->where('school_id', $schoolId)->whereNull('deleted_at')],
            'is_active' => ['sometimes', 'boolean'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);
        $query = $this->homeworkQuery($schoolId)
            ->with($this->homeworkRelations($schoolId))
            ->withCount(['submissions' => fn (Builder $builder) => $builder->where('school_id', $schoolId)]);

        if ($user->hasRole('teacher')) {
            $staff = $this->teacherForSchool($user, $schoolId);
            abort_unless($staff, 403);
            $pairs = $this->teacherPairs($user, $schoolId);
            $query->where('teacher_id', $staff->id);
            $this->scopeToTeacherPairs($query, $pairs);
        }

        $query
            ->when(isset($filters['class_id']), fn (Builder $builder) => $builder->where('class_id', $filters['class_id']))
            ->when(isset($filters['subject_id']), fn (Builder $builder) => $builder->where('subject_id', $filters['subject_id']))
            ->when(isset($filters['is_active']), fn (Builder $builder) => $builder->where('is_active', $filters['is_active']));

        $paginator = $query
            ->orderByDesc('due_date')
            ->orderByDesc('id')
            ->paginate($filters['per_page'] ?? 25);

        return $this->paginatedResponse(
            $paginator,
            fn (Homework $record): array => $this->presentHomework($record, $schoolId),
            $this->capabilities($user),
            'Homework loaded.',
        );
    }

    public function showHomework(Request $request, int $homeworkId): JsonResponse
    {
        [$user, $schoolId] = $this->authorizePermission($request, 'homework.view');
        $homework = $this->homeworkQuery($schoolId)
            ->with($this->homeworkRelations($schoolId))
            ->withCount(['submissions' => fn (Builder $builder) => $builder->where('school_id', $schoolId)])
            ->findOrFail($homeworkId);
        $this->assertTeacherOwnsHomework($user, $schoolId, $homework);

        return response()->json([
            'data' => [
                'homework' => $this->presentHomework($homework, $schoolId),
                'capabilities' => $this->capabilities($user),
            ],
            'message' => 'Homework loaded.',
        ]);
    }

    public function storeHomework(Request $request): JsonResponse
    {
        [$user, $schoolId] = $this->authorizePermission($request, 'homework.create');
        $data = $this->validateHomeworkData($request, $schoolId);
        $teacherId = $this->resolveTeacherId($user, $schoolId, $data['teacher_id'] ?? null);
        $this->assertTeacherAssignment($user, $schoolId, (int) $data['class_id'], (int) $data['subject_id']);
        unset($data['teacher_id']);
        $attachment = $this->storeUpload(
            $request->file('attachment'),
            "learning/homework/{$schoolId}",
        );

        $homework = Homework::create($data + [
            'school_id' => $schoolId,
            'teacher_id' => $teacherId,
            'attachment' => $attachment,
        ]);
        $homework->load($this->homeworkRelations($schoolId))->loadCount('submissions');

        return response()->json([
            'data' => $this->presentHomework($homework, $schoolId),
            'message' => 'Homework created.',
        ], 201);
    }

    public function updateHomework(Request $request, int $homeworkId): JsonResponse
    {
        [$user, $schoolId] = $this->authorizePermission($request, 'homework.create');
        $homework = $this->homeworkQuery($schoolId)->findOrFail($homeworkId);
        $this->assertTeacherOwnsHomework($user, $schoolId, $homework);
        $data = $this->validateHomeworkData($request, $schoolId);
        $teacherId = $this->resolveTeacherId($user, $schoolId, $data['teacher_id'] ?? null);
        $this->assertTeacherAssignment($user, $schoolId, (int) $data['class_id'], (int) $data['subject_id']);

        if ($user->hasRole('teacher') && (int) $homework->teacher_id !== $teacherId) {
            abort(403);
        }

        unset($data['teacher_id']);
        $newAttachment = $this->storeUpload(
            $request->file('attachment'),
            "learning/homework/{$schoolId}",
        );
        $oldAttachment = $homework->attachment;
        $homework->update($data + [
            'teacher_id' => $teacherId,
            'attachment' => $newAttachment ?? $oldAttachment,
        ]);
        if ($newAttachment !== null && $oldAttachment !== null) {
            $this->deleteStoredUpload($oldAttachment, "learning/homework/{$schoolId}");
        }
        $homework->load($this->homeworkRelations($schoolId))->loadCount('submissions');

        return response()->json([
            'data' => $this->presentHomework($homework, $schoolId),
            'message' => 'Homework updated.',
        ]);
    }

    public function lessonPlans(Request $request): JsonResponse
    {
        [$user, $schoolId] = $this->authorizePermission($request, 'lessons.view');
        $filters = $request->validate([
            'class_id' => ['sometimes', 'integer', Rule::exists('classes', 'id')->where('school_id', $schoolId)->whereNull('deleted_at')],
            'subject_id' => ['sometimes', 'integer', Rule::exists('subjects', 'id')->where('school_id', $schoolId)->whereNull('deleted_at')],
            'status' => ['sometimes', 'string', Rule::in(['draft', 'submitted', 'approved', 'rejected'])],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);
        $query = $this->lessonPlanQuery($schoolId)
            ->with($this->lessonPlanRelations($schoolId));

        if ($user->hasRole('teacher')) {
            $staff = $this->teacherForSchool($user, $schoolId);
            abort_unless($staff, 403);
            $query->where('teacher_id', $staff->id);
            $this->scopeToTeacherPairs($query, $this->teacherPairs($user, $schoolId));
        }

        $query
            ->when(isset($filters['class_id']), fn (Builder $builder) => $builder->where('class_id', $filters['class_id']))
            ->when(isset($filters['subject_id']), fn (Builder $builder) => $builder->where('subject_id', $filters['subject_id']))
            ->when(isset($filters['status']), fn (Builder $builder) => $builder->where('status', $filters['status']));
        $paginator = $query
            ->orderByDesc('week_start')
            ->orderByDesc('id')
            ->paginate($filters['per_page'] ?? 25);

        return $this->paginatedResponse(
            $paginator,
            fn (LessonPlan $record): array => $this->presentLessonPlan($record),
            $this->capabilities($user),
            'Lesson plans loaded.',
        );
    }

    public function showLessonPlan(Request $request, int $lessonPlanId): JsonResponse
    {
        [$user, $schoolId] = $this->authorizePermission($request, 'lessons.view');
        $lessonPlan = $this->lessonPlanQuery($schoolId)
            ->with($this->lessonPlanRelations($schoolId))
            ->findOrFail($lessonPlanId);
        $this->assertTeacherOwnsLessonPlan($user, $schoolId, $lessonPlan);

        return response()->json([
            'data' => [
                'lesson_plan' => $this->presentLessonPlan($lessonPlan),
                'capabilities' => $this->capabilities($user),
            ],
            'message' => 'Lesson plan loaded.',
        ]);
    }

    public function storeLessonPlan(Request $request): JsonResponse
    {
        [$user, $schoolId] = $this->authorizePermission($request, 'lessons.create');
        $data = $this->validateLessonPlanData($request, $schoolId, true);
        $teacherId = $this->resolveTeacherId($user, $schoolId, $data['teacher_id'] ?? null);
        $this->assertTeacherAssignment($user, $schoolId, (int) $data['class_id'], (int) $data['subject_id']);
        $action = $data['action'] ?? 'draft';
        unset($data['teacher_id'], $data['action']);
        $lessonPlan = LessonPlan::create([
            ...$data,
            'school_id' => $schoolId,
            'teacher_id' => $teacherId,
            'status' => $action === 'submit' ? 'submitted' : 'draft',
        ]);
        $lessonPlan->load($this->lessonPlanRelations($schoolId));

        return response()->json([
            'data' => $this->presentLessonPlan($lessonPlan),
            'message' => 'Lesson plan created.',
        ], 201);
    }

    public function updateLessonPlan(Request $request, int $lessonPlanId): JsonResponse
    {
        [$user, $schoolId] = $this->authorizePermission($request, 'lessons.create');
        $lessonPlan = $this->lessonPlanQuery($schoolId)->findOrFail($lessonPlanId);
        $this->assertTeacherOwnsLessonPlan($user, $schoolId, $lessonPlan);
        if (! in_array($lessonPlan->status, ['draft', 'rejected'], true)) {
            throw ValidationException::withMessages([
                'status' => 'Only draft or rejected lesson plans can be edited.',
            ]);
        }

        $data = $this->validateLessonPlanData($request, $schoolId, false);
        $this->assertTeacherAssignment($user, $schoolId, (int) ($data['class_id'] ?? $lessonPlan->class_id), (int) ($data['subject_id'] ?? $lessonPlan->subject_id));
        $action = $data['action'] ?? 'draft';
        unset($data['action'], $data['teacher_id']);
        if ($user->hasRole('teacher')) {
            $data['teacher_id'] = $lessonPlan->teacher_id;
        }
        $lessonPlan->update($data + [
            'status' => $action === 'submit' ? 'submitted' : 'draft',
            'reviewer_feedback' => null,
            'reviewed_by' => null,
            'reviewed_at' => null,
        ]);
        $lessonPlan->load($this->lessonPlanRelations($schoolId));

        return response()->json([
            'data' => $this->presentLessonPlan($lessonPlan),
            'message' => $action === 'submit' ? 'Lesson plan submitted for review.' : 'Lesson plan updated.',
        ]);
    }

    public function reviewLessonPlan(Request $request, int $lessonPlanId): JsonResponse
    {
        [$user, $schoolId] = $this->authorizePermission($request, 'lessons.approve');
        $data = $request->validate([
            'decision' => ['required', Rule::in(['approved', 'rejected'])],
            'reviewer_feedback' => ['nullable', 'string', 'max:5000'],
        ]);
        $lessonPlan = $this->lessonPlanQuery($schoolId)->findOrFail($lessonPlanId);
        if ($lessonPlan->status !== 'submitted') {
            throw ValidationException::withMessages([
                'status' => 'Only submitted lesson plans can be reviewed.',
            ]);
        }

        $lessonPlan->update([
            'status' => $data['decision'],
            'reviewer_feedback' => $data['reviewer_feedback'] ?? null,
            'reviewed_by' => $user->id,
            'reviewed_at' => now(),
        ]);
        $lessonPlan->load($this->lessonPlanRelations($schoolId));

        return response()->json([
            'data' => $this->presentLessonPlan($lessonPlan),
            'message' => 'Lesson plan review saved.',
        ]);
    }

    public function syllabi(Request $request): JsonResponse
    {
        [$user, $schoolId] = $this->authorizePermission($request, 'syllabus.view');
        $filters = $request->validate([
            'class_id' => ['sometimes', 'integer', Rule::exists('classes', 'id')->where('school_id', $schoolId)->whereNull('deleted_at')],
            'subject_id' => ['sometimes', 'integer', Rule::exists('subjects', 'id')->where('school_id', $schoolId)->whereNull('deleted_at')],
            'academic_year' => ['sometimes', 'string', 'max:20'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);
        $query = $this->syllabusQuery($schoolId)
            ->with($this->syllabusRelations($schoolId));

        if ($user->hasRole('teacher')) {
            $this->teacherForSchool($user, $schoolId) ?: abort(403);
            $this->scopeToTeacherPairs($query, $this->teacherPairs($user, $schoolId));
        }

        $query
            ->when(isset($filters['class_id']), fn (Builder $builder) => $builder->where('class_id', $filters['class_id']))
            ->when(isset($filters['subject_id']), fn (Builder $builder) => $builder->where('subject_id', $filters['subject_id']))
            ->when(isset($filters['academic_year']), fn (Builder $builder) => $builder->where('academic_year', $filters['academic_year']));
        $paginator = $query
            ->orderByDesc('academic_year')
            ->orderBy('title')
            ->paginate($filters['per_page'] ?? 25);

        return $this->paginatedResponse(
            $paginator,
            fn (Syllabus $record): array => $this->presentSyllabus($record, $schoolId),
            $this->capabilities($user),
            'Syllabi loaded.',
        );
    }

    public function showSyllabus(Request $request, int $syllabusId): JsonResponse
    {
        [$user, $schoolId] = $this->authorizePermission($request, 'syllabus.view');
        $syllabus = $this->syllabusQuery($schoolId)
            ->with($this->syllabusRelations($schoolId))
            ->findOrFail($syllabusId);
        if ($user->hasRole('teacher')) {
            $this->assertTeacherAssignment($user, $schoolId, (int) $syllabus->class_id, (int) $syllabus->subject_id);
        }

        return response()->json([
            'data' => [
                'syllabus' => $this->presentSyllabus($syllabus, $schoolId),
                'capabilities' => $this->capabilities($user),
            ],
            'message' => 'Syllabus loaded.',
        ]);
    }

    public function storeSyllabus(Request $request): JsonResponse
    {
        [, $schoolId] = $this->authorizePermission($request, 'syllabus.manage');
        $data = $this->validateSyllabusData($request, $schoolId);
        $this->assertSubjectBelongsToClass($schoolId, (int) $data['class_id'], (int) $data['subject_id']);
        $file = $this->storeUpload(
            $request->file('file'),
            "learning/syllabi/{$schoolId}",
        );
        $syllabus = Syllabus::create($data + [
            'school_id' => $schoolId,
            'file' => $file,
        ]);
        $syllabus->recalculateCompletion();
        $syllabus->save();
        $syllabus->load($this->syllabusRelations($schoolId));

        return response()->json([
            'data' => $this->presentSyllabus($syllabus, $schoolId),
            'message' => 'Syllabus created.',
        ], 201);
    }

    public function updateSyllabus(Request $request, int $syllabusId): JsonResponse
    {
        [$user, $schoolId] = $this->authorizePermission($request, 'syllabus.manage');
        $syllabus = $this->syllabusQuery($schoolId)->findOrFail($syllabusId);
        $data = $this->validateSyllabusData($request, $schoolId);
        $this->assertSubjectBelongsToClass($schoolId, (int) $syllabus->class_id, (int) $syllabus->subject_id);
        $newFile = $this->storeUpload(
            $request->file('file'),
            "learning/syllabi/{$schoolId}",
        );
        $oldFile = $syllabus->file;
        $syllabus->update($data + ['file' => $newFile ?? $oldFile]);
        $syllabus->recalculateCompletion();
        $syllabus->save();
        if ($newFile !== null && $oldFile !== null) {
            $this->deleteStoredUpload($oldFile, "learning/syllabi/{$schoolId}");
        }
        $syllabus->load($this->syllabusRelations($schoolId));

        return response()->json([
            'data' => $this->presentSyllabus($syllabus, $schoolId),
            'message' => 'Syllabus updated.',
        ]);
    }

    public function studentLearning(Request $request): JsonResponse
    {
        $schoolId = $this->schoolId($request);
        $student = Student::query()
            ->where('school_id', $schoolId)
            ->where('user_id', $request->user()->id)
            ->with([
                'schoolClass' => fn ($query) => $query->where('school_id', $schoolId)->select('id', 'name'),
                'section' => fn ($query) => $query->where('school_id', $schoolId)->select('id', 'name'),
            ])
            ->first();

        if (! $student) {
            return response()->json([
                'data' => ['linked' => false, 'student' => null, 'homework' => [], 'lesson_plans' => [], 'syllabi' => []],
                'message' => 'No student record is linked to this account.',
            ]);
        }

        return response()->json([
            'data' => [
                'linked' => true,
                'student' => $this->studentSummary($student),
                ...$this->familyLearning($student, $schoolId),
            ],
            'message' => 'Learning records loaded.',
        ]);
    }

    public function parentLearning(Request $request): JsonResponse
    {
        $schoolId = $this->schoolId($request);
        $guardian = Guardian::query()
            ->where('school_id', $schoolId)
            ->where('user_id', $request->user()->id)
            ->with([
                'students' => fn ($query) => $query
                    ->where('school_id', $schoolId)
                    ->with([
                        'schoolClass' => fn ($classQuery) => $classQuery->where('school_id', $schoolId)->select('id', 'name'),
                        'section' => fn ($sectionQuery) => $sectionQuery->where('school_id', $schoolId)->select('id', 'name'),
                    ]),
            ])
            ->first();

        if (! $guardian) {
            return response()->json([
                'data' => ['linked' => false, 'children' => []],
                'message' => 'No guardian record is linked to this account.',
            ]);
        }

        $children = $guardian->students->map(fn (Student $student): array => [
            ...$this->studentSummary($student),
            ...$this->familyLearning($student, $schoolId),
        ])->values();

        return response()->json([
            'data' => ['linked' => true, 'children' => $children],
            'message' => 'Learning records loaded.',
        ]);
    }

    public function downloadHomeworkAttachment(int $homeworkId)
    {
        $homework = Homework::query()
            ->whereNotNull('attachment')
            ->findOrFail($homeworkId);
        $this->assertPrivateFile($homework->attachment, "learning/homework/{$homework->school_id}");

        return Storage::disk('local')->download($homework->attachment);
    }

    public function downloadSyllabusFile(int $syllabusId)
    {
        $syllabus = Syllabus::query()
            ->whereNotNull('file')
            ->findOrFail($syllabusId);
        $this->assertPrivateFile($syllabus->file, "learning/syllabi/{$syllabus->school_id}");

        return Storage::disk('local')->download($syllabus->file);
    }

    private function familyLearning(Student $student, int $schoolId): array
    {
        $homework = $this->homeworkQuery($schoolId)
            ->where('class_id', $student->class_id)
            ->where('is_active', true)
            ->with($this->homeworkRelations($schoolId))
            ->orderByDesc('due_date')
            ->orderByDesc('id')
            ->get()
            ->map(fn (Homework $record): array => $this->presentHomework($record, $schoolId, false))
            ->values();
        $lessonPlans = $this->lessonPlanQuery($schoolId)
            ->where('class_id', $student->class_id)
            ->where('status', 'approved')
            ->with($this->lessonPlanRelations($schoolId))
            ->orderByDesc('week_start')
            ->orderByDesc('id')
            ->get()
            ->map(fn (LessonPlan $record): array => $this->presentLessonPlan($record))
            ->values();
        $syllabi = $this->syllabusQuery($schoolId)
            ->where('class_id', $student->class_id)
            ->with($this->syllabusRelations($schoolId))
            ->orderByDesc('academic_year')
            ->orderBy('title')
            ->get()
            ->map(fn (Syllabus $record): array => $this->presentSyllabus($record, $schoolId))
            ->values();

        return [
            'homework' => $homework,
            'lesson_plans' => $lessonPlans,
            'syllabi' => $syllabi,
        ];
    }

    private function validateHomeworkData(Request $request, int $schoolId): array
    {
        $data = $request->validate([
            'class_id' => [
                'required',
                'integer',
                Rule::exists('classes', 'id')->where('school_id', $schoolId)->whereNull('deleted_at'),
            ],
            'subject_id' => [
                'required',
                'integer',
                Rule::exists('subjects', 'id')
                    ->where('school_id', $schoolId)
                    ->where('class_id', $request->input('class_id'))
                    ->whereNull('deleted_at'),
            ],
            'teacher_id' => [
                'sometimes',
                'nullable',
                'integer',
                Rule::exists('staff', 'id')->where('school_id', $schoolId)->where('status', 'active')->whereNull('deleted_at'),
            ],
            'title' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:10000'],
            'due_date' => ['required', 'date'],
            'is_active' => ['sometimes', 'boolean'],
            'attachment' => ['sometimes', 'nullable', 'file', 'mimes:pdf,doc,docx,jpg,jpeg,png', 'max:10240'],
        ]);
        unset($data['attachment']);

        return $data;
    }

    private function validateLessonPlanData(Request $request, int $schoolId, bool $isCreate): array
    {
        return $request->validate([
            'class_id' => [
                $isCreate ? 'required' : 'sometimes',
                'integer',
                Rule::exists('classes', 'id')->where('school_id', $schoolId)->whereNull('deleted_at'),
            ],
            'subject_id' => [
                $isCreate ? 'required' : 'sometimes',
                'integer',
                Rule::exists('subjects', 'id')
                    ->where('school_id', $schoolId)
                    ->where('class_id', $request->input('class_id'))
                    ->whereNull('deleted_at'),
            ],
            'teacher_id' => [
                'sometimes',
                'nullable',
                'integer',
                Rule::exists('staff', 'id')->where('school_id', $schoolId)->where('status', 'active')->whereNull('deleted_at'),
            ],
            'title' => ['required', 'string', 'max:255'],
            'objectives' => ['nullable', 'string', 'max:5000'],
            'content' => ['nullable', 'string', 'max:10000'],
            'teaching_methods' => ['nullable', 'string', 'max:5000'],
            'resources' => ['nullable', 'string', 'max:5000'],
            'week_start' => ['required', 'date'],
            'action' => ['sometimes', Rule::in(['draft', 'submit'])],
        ]);
    }

    private function validateSyllabusData(Request $request, int $schoolId): array
    {
        $data = $request->validate([
            'class_id' => [
                'required',
                'integer',
                Rule::exists('classes', 'id')->where('school_id', $schoolId)->whereNull('deleted_at'),
            ],
            'subject_id' => [
                'required',
                'integer',
                Rule::exists('subjects', 'id')
                    ->where('school_id', $schoolId)
                    ->where('class_id', $request->input('class_id'))
                    ->whereNull('deleted_at'),
            ],
            'academic_year' => ['required', 'string', 'max:20'],
            'title' => ['required', 'string', 'max:255'],
            'topics' => ['sometimes', 'array', 'max:200'],
            'topics.*.title' => ['required', 'string', 'max:255'],
            'topics.*.covered' => ['sometimes', 'boolean'],
            'file' => ['sometimes', 'nullable', 'file', 'mimes:pdf', 'max:10240'],
        ]);

        if (isset($data['topics'])) {
            $data['topics'] = collect($data['topics'])
                ->map(fn (array $topic): array => [
                    'title' => trim($topic['title']),
                    'covered' => (bool) ($topic['covered'] ?? false),
                ])
                ->values()
                ->all();
        }

        unset($data['file']);

        return $data;
    }

    private function resolveTeacherId(User $user, int $schoolId, ?int $requestedTeacherId): ?int
    {
        if ($user->hasRole('teacher')) {
            $staff = $this->teacherForSchool($user, $schoolId);
            abort_unless($staff, 403);

            return (int) $staff->id;
        }

        if ($requestedTeacherId !== null) {
            return (int) $requestedTeacherId;
        }

        return null;
    }

    private function assertTeacherOwnsHomework(User $user, int $schoolId, Homework $homework): void
    {
        if (! $user->hasRole('teacher')) {
            return;
        }

        $staff = $this->teacherForSchool($user, $schoolId);
        abort_unless(
            $staff
                && (int) $homework->teacher_id === (int) $staff->id
                && $this->isTeacherPairAssigned($user, $schoolId, (int) $homework->class_id, (int) $homework->subject_id),
            403,
        );
    }

    private function assertTeacherOwnsLessonPlan(User $user, int $schoolId, LessonPlan $lessonPlan): void
    {
        if (! $user->hasRole('teacher')) {
            return;
        }

        $staff = $this->teacherForSchool($user, $schoolId);
        abort_unless(
            $staff
                && (int) $lessonPlan->teacher_id === (int) $staff->id
                && $this->isTeacherPairAssigned($user, $schoolId, (int) $lessonPlan->class_id, (int) $lessonPlan->subject_id),
            403,
        );
    }

    private function assertTeacherAssignment(User $user, int $schoolId, int $classId, int $subjectId): void
    {
        if (! $user->hasRole('teacher')) {
            return;
        }

        abort_unless($this->isTeacherPairAssigned($user, $schoolId, $classId, $subjectId), 403);
    }

    private function isTeacherPairAssigned(User $user, int $schoolId, int $classId, int $subjectId): bool
    {
        return $this->teacherPairs($user, $schoolId)->contains(
            fn (array $pair): bool => $pair['class_id'] === $classId && $pair['subject_id'] === $subjectId,
        );
    }

    private function teacherPairs(User $user, int $schoolId): Collection
    {
        $staff = $this->teacherForSchool($user, $schoolId);
        if (! $staff) {
            return collect();
        }

        $assignments = Timetable::query()
            ->where('school_id', $schoolId)
            ->where('teacher_id', $staff->id)
            ->get(['class_id', 'subject_id', 'section_id'])
            ->groupBy(fn (Timetable $row): string => $row->class_id.':'.$row->subject_id);
        $sectionsByClass = Section::query()
            ->where('school_id', $schoolId)
            ->get(['id', 'class_id'])
            ->groupBy('class_id');

        return $assignments->map(function (Collection $rows, string $key) use ($sectionsByClass): ?array {
            [$classId, $subjectId] = array_map('intval', explode(':', $key));
            $classSections = $sectionsByClass->get($classId, collect())->pluck('id');
            $assignedSections = $rows->pluck('section_id')->filter()->unique();
            $coversAllSections = $rows->contains(fn (Timetable $row): bool => $row->section_id === null)
                || ($classSections->isEmpty()
                    ? $rows->contains(fn (Timetable $row): bool => $row->section_id === null)
                    : $classSections->diff($assignedSections)->isEmpty());

            return $coversAllSections ? ['class_id' => $classId, 'subject_id' => $subjectId] : null;
        })->filter()->values();
    }

    private function scopeToTeacherPairs(Builder $query, Collection $pairs): Builder
    {
        if ($pairs->isEmpty()) {
            return $query->whereIn('class_id', []);
        }

        return $query->where(function (Builder $builder) use ($pairs): void {
            foreach ($pairs as $pair) {
                $builder->orWhere(function (Builder $pairQuery) use ($pair): void {
                    $pairQuery
                        ->where('class_id', $pair['class_id'])
                        ->where('subject_id', $pair['subject_id']);
                });
            }
        });
    }

    private function teacherForSchool(User $user, int $schoolId): ?Staff
    {
        return Staff::query()
            ->where('school_id', $schoolId)
            ->where('user_id', $user->id)
            ->where('status', 'active')
            ->first(['id']);
    }

    private function assertSubjectBelongsToClass(int $schoolId, int $classId, int $subjectId): void
    {
        abort_unless(
            Subject::query()
                ->where('school_id', $schoolId)
                ->where('class_id', $classId)
                ->whereKey($subjectId)
                ->exists(),
            422,
        );
    }

    private function authorizeLearningOptions(Request $request): array
    {
        $user = $request->user();
        abort_unless(
            $user instanceof User && collect([
                'homework.view',
                'lessons.view',
                'syllabus.view',
            ])->contains(fn (string $permission): bool => $user->can($permission)),
            403,
        );

        return [$user, $this->schoolId($request)];
    }

    private function authorizePermission(Request $request, string $permission): array
    {
        $user = $request->user();
        abort_unless($user instanceof User && $user->can($permission), 403);

        return [$user, $this->schoolId($request)];
    }

    private function schoolId(Request $request): int
    {
        $schoolId = $request->user()?->school_id;
        abort_unless($schoolId, 403, 'A school context is required for this account.');

        return (int) $schoolId;
    }

    private function capabilities(User $user): array
    {
        return [
            'can_create_homework' => $user->can('homework.create'),
            'can_edit_homework' => $user->can('homework.create'),
            'can_create_lesson_plan' => $user->can('lessons.create'),
            'can_edit_lesson_plan' => $user->can('lessons.create'),
            'can_review_lesson_plans' => $user->can('lessons.approve'),
            'can_manage_syllabus' => $user->can('syllabus.manage'),
        ];
    }

    private function homeworkQuery(int $schoolId): Builder
    {
        return Homework::query()
            ->where('school_id', $schoolId)
            ->whereHas('schoolClass', fn (Builder $query) => $query->where('school_id', $schoolId))
            ->whereHas('subject', fn (Builder $query) => $query->where('school_id', $schoolId));
    }

    private function lessonPlanQuery(int $schoolId): Builder
    {
        return LessonPlan::query()
            ->where('school_id', $schoolId)
            ->whereHas('schoolClass', fn (Builder $query) => $query->where('school_id', $schoolId))
            ->whereHas('subject', fn (Builder $query) => $query->where('school_id', $schoolId));
    }

    private function syllabusQuery(int $schoolId): Builder
    {
        return Syllabus::query()
            ->where('school_id', $schoolId)
            ->whereHas('schoolClass', fn (Builder $query) => $query->where('school_id', $schoolId))
            ->whereHas('subject', fn (Builder $query) => $query->where('school_id', $schoolId));
    }

    private function homeworkRelations(int $schoolId): array
    {
        return [
            'schoolClass' => fn ($query) => $query->where('school_id', $schoolId)->select('id', 'name'),
            'subject' => fn ($query) => $query->where('school_id', $schoolId)->select('id', 'class_id', 'name'),
            'teacher' => fn ($query) => $query->where('school_id', $schoolId)->select('id', 'first_name', 'last_name'),
        ];
    }

    private function lessonPlanRelations(int $schoolId): array
    {
        return [
            'schoolClass' => fn ($query) => $query->where('school_id', $schoolId)->select('id', 'name'),
            'subject' => fn ($query) => $query->where('school_id', $schoolId)->select('id', 'class_id', 'name'),
            'teacher' => fn ($query) => $query->where('school_id', $schoolId)->select('id', 'first_name', 'last_name'),
            'reviewer' => fn ($query) => $query->select('id', 'name'),
        ];
    }

    private function syllabusRelations(int $schoolId): array
    {
        return [
            'schoolClass' => fn ($query) => $query->where('school_id', $schoolId)->select('id', 'name'),
            'subject' => fn ($query) => $query->where('school_id', $schoolId)->select('id', 'class_id', 'name'),
        ];
    }

    private function presentHomework(Homework $homework, int $schoolId, bool $includeSubmissionCount = true): array
    {
        $data = [
            'id' => $homework->id,
            'title' => $homework->title,
            'description' => $homework->description,
            'due_date' => $homework->due_date?->toDateString(),
            'is_active' => (bool) $homework->is_active,
            'attachment_url' => $homework->attachment
                ? $this->signedFileUrl('api.v1.learning.homework-file', 'homeworkId', $homework->id, $homework->attachment, "learning/homework/{$schoolId}")
                : null,
            'class' => $homework->schoolClass ? ['id' => $homework->schoolClass->id, 'name' => $homework->schoolClass->name] : null,
            'subject' => $homework->subject ? ['id' => $homework->subject->id, 'name' => $homework->subject->name] : null,
            'teacher' => $homework->teacher ? ['id' => $homework->teacher->id, 'name' => $homework->teacher->full_name] : null,
        ];
        if ($includeSubmissionCount) {
            $data['submission_count'] = (int) ($homework->submissions_count ?? 0);
        }

        return $data;
    }

    private function presentLessonPlan(LessonPlan $lessonPlan): array
    {
        return [
            'id' => $lessonPlan->id,
            'title' => $lessonPlan->title,
            'objectives' => $lessonPlan->objectives,
            'content' => $lessonPlan->content,
            'teaching_methods' => $lessonPlan->teaching_methods,
            'resources' => $lessonPlan->resources,
            'week_start' => $lessonPlan->week_start?->toDateString(),
            'status' => $lessonPlan->status,
            'reviewer_feedback' => $lessonPlan->reviewer_feedback,
            'reviewed_at' => $lessonPlan->reviewed_at?->toIso8601String(),
            'class' => $lessonPlan->schoolClass ? ['id' => $lessonPlan->schoolClass->id, 'name' => $lessonPlan->schoolClass->name] : null,
            'subject' => $lessonPlan->subject ? ['id' => $lessonPlan->subject->id, 'name' => $lessonPlan->subject->name] : null,
            'teacher' => $lessonPlan->teacher ? ['id' => $lessonPlan->teacher->id, 'name' => $lessonPlan->teacher->full_name] : null,
            'reviewer' => $lessonPlan->reviewer ? ['id' => $lessonPlan->reviewer->id, 'name' => $lessonPlan->reviewer->name] : null,
        ];
    }

    private function presentSyllabus(Syllabus $syllabus, int $schoolId): array
    {
        return [
            'id' => $syllabus->id,
            'title' => $syllabus->title,
            'academic_year' => $syllabus->academic_year,
            'topics' => $syllabus->topics ?? [],
            'completion_percent' => (float) $syllabus->completion_percent,
            'file_url' => $syllabus->file
                ? $this->signedFileUrl('api.v1.learning.syllabus-file', 'syllabusId', $syllabus->id, $syllabus->file, "learning/syllabi/{$schoolId}")
                : null,
            'class' => $syllabus->schoolClass ? ['id' => $syllabus->schoolClass->id, 'name' => $syllabus->schoolClass->name] : null,
            'subject' => $syllabus->subject ? ['id' => $syllabus->subject->id, 'name' => $syllabus->subject->name] : null,
        ];
    }

    private function studentSummary(Student $student): array
    {
        return [
            'id' => $student->id,
            'full_name' => $student->full_name,
            'class' => $student->schoolClass?->name,
            'section' => $student->section?->name,
        ];
    }

    private function signedFileUrl(
        string $routeName,
        string $parameter,
        int $recordId,
        string $path,
        string $directory,
    ): ?string {
        if (! str_starts_with($path, "{$directory}/") || ! Storage::disk('local')->exists($path)) {
            Log::warning('Learning attachment is unavailable.', [
                'route' => $routeName,
                'record_id' => $recordId,
            ]);

            return null;
        }

        return URL::temporarySignedRoute(
            $routeName,
            now()->addMinutes(10),
            [$parameter => $recordId],
        );
    }

    private function assertPrivateFile(?string $path, string $directory): void
    {
        abort_unless(
            $path !== null
                && str_starts_with($path, "{$directory}/")
                && Storage::disk('local')->exists($path),
            404,
        );
    }

    private function deleteStoredUpload(string $path, string $directory): void
    {
        if (str_starts_with($path, "{$directory}/") && ! Storage::disk('local')->delete($path)) {
            Log::warning('Replaced learning attachment could not be removed.', [
                'directory' => $directory,
            ]);
        }
    }

    private function storeUpload(?UploadedFile $file, string $directory): ?string
    {
        if (! $file) {
            return null;
        }

        $path = $file->store($directory, 'local');
        if (! is_string($path) || $path === '') {
            throw new RuntimeException('The uploaded learning file could not be stored.');
        }

        return $path;
    }

    private function paginatedResponse($paginator, callable $present, array $capabilities, string $message): JsonResponse
    {
        return response()->json([
            'data' => $paginator->getCollection()->map($present)->values(),
            'meta' => [
                'total' => $paginator->total(),
                'per_page' => $paginator->perPage(),
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
            ],
            'links' => [
                'first' => $paginator->url(1),
                'last' => $paginator->url($paginator->lastPage()),
                'prev' => $paginator->previousPageUrl(),
                'next' => $paginator->nextPageUrl(),
            ],
            'capabilities' => $capabilities,
            'message' => $message,
        ]);
    }
}
