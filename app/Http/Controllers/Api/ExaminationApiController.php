<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Exam;
use App\Models\Guardian;
use App\Models\Mark;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Staff;
use App\Models\Student;
use App\Models\Subject;
use App\Models\Timetable;
use App\Models\User;
use App\Services\GradingService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ExaminationApiController extends Controller
{
    public function studentResults(Request $request): JsonResponse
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
                'data' => ['linked' => false, 'student' => null, 'exams' => []],
                'message' => 'No student record is linked to this account.',
            ]);
        }

        return response()->json([
            'data' => [
                'linked' => true,
                'student' => $this->studentSummary($student),
                'exams' => $this->publishedResults($student),
            ],
            'message' => 'Published examination results loaded.',
        ]);
    }

    public function parentResults(Request $request): JsonResponse
    {
        $schoolId = $this->schoolId($request);
        $guardian = Guardian::query()
            ->where('school_id', $schoolId)
            ->where('user_id', $request->user()->id)
            ->with([
                'students' => fn ($query) => $query
                    ->where('school_id', $schoolId)
                    ->with([
                        'schoolClass' => fn ($classQuery) => $classQuery
                            ->where('school_id', $schoolId)
                            ->select('id', 'name'),
                        'section' => fn ($sectionQuery) => $sectionQuery
                            ->where('school_id', $schoolId)
                            ->select('id', 'name'),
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
            'exams' => $this->publishedResults($student),
        ])->values();

        return response()->json([
            'data' => ['linked' => true, 'children' => $children],
            'message' => 'Published examination results loaded.',
        ]);
    }

    public function index(Request $request): JsonResponse
    {
        [$user, $schoolId] = $this->authorizeExamView($request);
        $filters = $request->validate([
            'class_id' => [
                'sometimes',
                'nullable',
                'integer',
                Rule::exists('classes', 'id')
                    ->where('school_id', $schoolId)
                    ->whereNull('deleted_at'),
            ],
            'type' => ['sometimes', 'string', Rule::in(['unit_test', 'mid_term', 'final', 'custom'])],
            'status' => ['sometimes', 'string', Rule::in(['draft', 'published', 'completed'])],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $scopeQuery = $this->examQuery($schoolId);
        if ($user->hasRole('teacher')) {
            $staff = $this->teacherForSchool($user, $schoolId);
            $classIds = $staff
                ? Timetable::query()
                    ->where('school_id', $schoolId)
                    ->where('teacher_id', $staff->id)
                    ->distinct()
                    ->pluck('class_id')
                : collect();
            $scopeQuery->whereIn('class_id', $classIds);
        }

        $statusCounts = (clone $scopeQuery)
            ->selectRaw('status, COUNT(*) AS aggregate')
            ->groupBy('status')
            ->pluck('aggregate', 'status');
        $stats = [
            'total' => (int) $statusCounts->sum(),
            'draft' => (int) ($statusCounts['draft'] ?? 0),
            'published' => (int) ($statusCounts['published'] ?? 0),
            'completed' => (int) ($statusCounts['completed'] ?? 0),
        ];

        $query = (clone $scopeQuery)
            ->with('schoolClass:id,name')
            ->when(isset($filters['class_id']), fn (Builder $builder) => $builder->where('class_id', $filters['class_id']))
            ->when(isset($filters['type']), fn (Builder $builder) => $builder->where('type', $filters['type']))
            ->when(isset($filters['status']), fn (Builder $builder) => $builder->where('status', $filters['status']));

        $classes = $user->can('exams.create') || $user->can('exams.edit')
            ? SchoolClass::query()
                ->where('school_id', $schoolId)
                ->orderBy('numeric_name')
                ->orderBy('name')
                ->get(['id', 'name'])
                ->map(fn (SchoolClass $class): array => ['id' => $class->id, 'name' => $class->name])
                ->values()
            : collect();

        $perPage = $filters['per_page'] ?? 20;
        $paginator = $query
            ->orderByDesc('start_date')
            ->orderByDesc('id')
            ->paginate($perPage);

        return response()->json([
            'data' => $paginator->getCollection()
                ->map(fn (Exam $exam): array => $this->presentExam($exam))
                ->values(),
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
            'options' => ['classes' => $classes],
            'capabilities' => $this->examCapabilities($user),
            'stats' => $stats,
            'message' => 'Examinations loaded.',
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        [, $schoolId] = $this->authorizeExamAction($request, 'exams.create');
        $data = $this->validateExamData($request, $schoolId);
        $exam = Exam::create($data + ['school_id' => $schoolId]);
        $exam->load(['schoolClass' => fn ($query) => $query
            ->where('school_id', $schoolId)
            ->select('id', 'name')]);

        return response()->json([
            'data' => $this->presentExam($exam),
            'message' => 'Examination created.',
        ], 201);
    }

    public function update(Request $request, int $examId): JsonResponse
    {
        [, $schoolId] = $this->authorizeExamAction($request, 'exams.edit');
        $exam = $this->examQuery($schoolId)->findOrFail($examId);
        $data = $this->validateExamData($request, $schoolId);

        if ((int) $exam->class_id !== (int) $data['class_id'] && $exam->marks()->exists()) {
            throw ValidationException::withMessages([
                'class_id' => 'The examination class cannot be changed after marks have been recorded.',
            ]);
        }

        $exam->update($data);
        $exam->load(['schoolClass' => fn ($query) => $query
            ->where('school_id', $schoolId)
            ->select('id', 'name')]);

        return response()->json([
            'data' => $this->presentExam($exam),
            'message' => 'Examination updated.',
        ]);
    }

    public function destroy(Request $request, int $examId): JsonResponse
    {
        [, $schoolId] = $this->authorizeExamAction($request, 'exams.delete');
        $exam = $this->examQuery($schoolId)->findOrFail($examId);
        $exam->delete();

        return response()->json([
            'data' => ['id' => $exam->id],
            'message' => 'Examination deleted.',
        ]);
    }

    public function show(Request $request, int $examId): JsonResponse
    {
        [$user, $schoolId] = $this->authorizeExamView($request);
        $exam = $this->examQuery($schoolId)
            ->with('schoolClass:id,name')
            ->findOrFail($examId);
        $assignments = $this->teacherAssignments($user, $schoolId, $exam);
        $subjects = $this->subjectsForExam($schoolId, $exam, $assignments);

        return response()->json([
            'data' => [
                'exam' => $this->presentExam($exam),
                'subjects' => $subjects->map(fn (Subject $subject): array => $this->presentSubject($subject))->values(),
                'capabilities' => $this->examCapabilities($user),
                'class_locked' => $exam->marks()->exists(),
            ],
            'message' => 'Examination details loaded.',
        ]);
    }

    public function marks(Request $request, int $examId): JsonResponse
    {
        [$user, $schoolId] = $this->authorizeMarksView($request);
        $exam = $this->examQuery($schoolId)->findOrFail($examId);
        $assignments = $this->teacherAssignments($user, $schoolId, $exam);
        $filters = $this->validateSectionFilter($request, $schoolId, $exam);
        $sections = $this->sectionsForExam($schoolId, $exam, $assignments);
        $sectionId = $filters['section_id'] ?? null;

        if ($sectionId !== null && ! $sections->contains('id', (int) $sectionId)) {
            abort(403);
        }

        $subjects = $this->subjectsForExam($schoolId, $exam, $assignments);
        $students = $this->studentsForExam($schoolId, $exam, $assignments, $sectionId)
            ->with('section:id,name')
            ->orderBy('roll_no')
            ->orderBy('first_name')
            ->get(['id', 'first_name', 'last_name', 'roll_no', 'section_id']);
        $marks = Mark::query()
            ->where('school_id', $schoolId)
            ->where('exam_id', $exam->id)
            ->whereIn('student_id', $students->pluck('id'))
            ->whereIn('subject_id', $subjects->pluck('id'))
            ->get()
            ->groupBy('student_id')
            ->map(fn (Collection $studentMarks): Collection => $studentMarks->keyBy('subject_id'));

        return response()->json([
            'data' => [
                'exam' => $this->presentExam($exam),
                'sections' => $sections->map(fn (Section $section): array => [
                    'id' => $section->id,
                    'name' => $section->name,
                ])->values(),
                'selected_section_id' => $sectionId === null ? null : (int) $sectionId,
                'subjects' => $subjects->map(fn (Subject $subject): array => $this->presentSubject($subject))->values(),
                'students' => $students->map(function (Student $student) use ($subjects, $marks): array {
                    $studentMarks = $marks->get($student->id, collect());

                    return [
                        'id' => $student->id,
                        'full_name' => $student->full_name,
                        'roll_no' => $student->roll_no,
                        'section' => $student->section ? [
                            'id' => $student->section->id,
                            'name' => $student->section->name,
                        ] : null,
                        'marks' => $subjects->map(function (Subject $subject) use ($studentMarks): array {
                            $mark = $studentMarks->get($subject->id);

                            return [
                                'subject_id' => $subject->id,
                                'marks_obtained' => $mark?->marks_obtained === null
                                    ? null
                                    : (float) $mark->marks_obtained,
                                'grade' => $mark?->grade,
                                'gpa' => $mark?->gpa === null ? null : (float) $mark->gpa,
                                'is_absent' => (bool) ($mark?->is_absent ?? false),
                                'remarks' => $mark?->remarks,
                            ];
                        })->values(),
                    ];
                })->values(),
                'can_enter' => $user->can('marks.entry'),
            ],
            'message' => 'Examination marks loaded.',
        ]);
    }

    public function saveMarks(Request $request, int $examId): JsonResponse
    {
        [$user, $schoolId] = $this->authorizeMarksEntry($request);
        $exam = $this->examQuery($schoolId)->findOrFail($examId);
        $assignments = $this->teacherAssignments($user, $schoolId, $exam);
        $filters = $this->validateSectionFilter($request, $schoolId, $exam);
        $sections = $this->sectionsForExam($schoolId, $exam, $assignments);
        $sectionId = $filters['section_id'] ?? null;

        if ($sectionId !== null && ! $sections->contains('id', (int) $sectionId)) {
            abort(403);
        }

        $subjects = $this->subjectsForExam($schoolId, $exam, $assignments);
        $students = $this->studentsForExam($schoolId, $exam, $assignments, $sectionId)->get(['id']);
        $data = $request->validate([
            'section_id' => ['sometimes', 'nullable', 'integer'],
            'marks' => ['required', 'array', 'min:1', 'max:2000'],
            'marks.*.student_id' => ['required', 'integer', Rule::in($students->pluck('id')->all())],
            'marks.*.subject_id' => ['required', 'integer', Rule::in($subjects->pluck('id')->all())],
            'marks.*.marks_obtained' => ['nullable', 'numeric', 'min:0'],
            'marks.*.is_absent' => ['sometimes', 'boolean'],
            'marks.*.remarks' => ['nullable', 'string', 'max:200'],
        ]);

        $subjectsById = $subjects->keyBy('id');
        $seenRows = [];
        foreach ($data['marks'] as $index => $row) {
            $key = $row['student_id'] . ':' . $row['subject_id'];
            if (isset($seenRows[$key])) {
                throw ValidationException::withMessages([
                    "marks.{$index}.subject_id" => 'A student can have only one mark row per subject.',
                ]);
            }
            $seenRows[$key] = true;

            $subject = $subjectsById->get($row['subject_id']);
            if (
                ! ($row['is_absent'] ?? false)
                && isset($row['marks_obtained'])
                && (float) $row['marks_obtained'] > (float) $subject->full_marks
            ) {
                throw ValidationException::withMessages([
                    "marks.{$index}.marks_obtained" => "Marks cannot exceed {$subject->full_marks}.",
                ]);
            }
        }

        $grading = new GradingService($schoolId);
        DB::transaction(function () use ($data, $exam, $schoolId, $grading, $subjectsById): void {
            foreach ($data['marks'] as $row) {
                $isAbsent = $row['is_absent'] ?? false;
                $marksObtained = $isAbsent ? null : ($row['marks_obtained'] ?? null);
                $graded = $marksObtained === null
                    ? ['grade' => null, 'gpa' => null]
                    : $grading->calculate((float) $marksObtained, (float) $subjectsById->get($row['subject_id'])->full_marks);

                Mark::updateOrCreate(
                    [
                        'exam_id' => $exam->id,
                        'student_id' => $row['student_id'],
                        'subject_id' => $row['subject_id'],
                    ],
                    [
                        'school_id' => $schoolId,
                        'marks_obtained' => $marksObtained,
                        'grade' => $graded['grade'],
                        'gpa' => $graded['gpa'],
                        'is_absent' => $isAbsent,
                        'remarks' => $row['remarks'] ?? null,
                    ],
                );
            }
        });

        return response()->json([
            'data' => ['saved_count' => count($data['marks'])],
            'message' => 'Examination marks saved.',
        ]);
    }

    private function publishedResults(Student $student): array
    {
        $exams = Exam::query()
            ->where('school_id', $student->school_id)
            ->where('class_id', $student->class_id)
            ->where('status', 'published')
            ->whereHas('schoolClass', fn (Builder $query) => $query->where('school_id', $student->school_id))
            ->whereHas('marks', fn (Builder $query) => $query
                ->where('school_id', $student->school_id)
                ->where('student_id', $student->id))
            ->with(['marks' => fn ($query) => $query
                ->where('school_id', $student->school_id)
                ->where('student_id', $student->id)])
            ->orderByDesc('start_date')
            ->orderByDesc('id')
            ->get();
        $subjects = Subject::query()
            ->where('school_id', $student->school_id)
            ->where('class_id', $student->class_id)
            ->orderBy('name')
            ->get()
            ->keyBy('id');

        return $exams->map(function (Exam $exam) use ($subjects): array {
            $examMarks = $exam->marks->keyBy('subject_id');
            $obtained = 0.0;
            $total = 0;
            $failed = false;
            $gpas = [];
            $rows = $subjects->map(function (Subject $subject) use (
                $examMarks,
                &$obtained,
                &$total,
                &$failed,
                &$gpas,
            ): array {
                $mark = $examMarks->get($subject->id);
                $score = $mark && ! $mark->is_absent ? (float) $mark->marks_obtained : 0.0;
                $total += (int) $subject->full_marks;
                $obtained += $score;
                $failed = $failed || ($mark && ($mark->grade === 'F' || $mark->is_absent));
                if ($mark?->gpa !== null) {
                    $gpas[] = (float) $mark->gpa;
                }

                return [
                    'subject_id' => $subject->id,
                    'subject' => $subject->name,
                    'marks_obtained' => $mark?->marks_obtained === null
                        ? null
                        : (float) $mark->marks_obtained,
                    'full_marks' => (int) $subject->full_marks,
                    'pass_marks' => (int) $subject->pass_marks,
                    'grade' => $mark?->grade,
                    'gpa' => $mark?->gpa === null ? null : (float) $mark->gpa,
                    'is_absent' => (bool) ($mark?->is_absent ?? false),
                    'remarks' => $mark?->remarks,
                ];
            })->values();

            return [
                'id' => $exam->id,
                'name' => $exam->name,
                'type' => $exam->type,
                'start_date' => $exam->start_date?->toDateString(),
                'end_date' => $exam->end_date?->toDateString(),
                'summary' => [
                    'marks_obtained' => round($obtained, 2),
                    'total_marks' => $total,
                    'percentage' => $total > 0 ? round(($obtained / $total) * 100, 2) : 0,
                    'average_gpa' => count($gpas) > 0 ? round(array_sum($gpas) / count($gpas), 2) : null,
                    'failed' => $failed,
                ],
                'subjects' => $rows,
            ];
        })->values()->all();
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

    private function authorizeExamView(Request $request): array
    {
        return $this->authorizeExamAction($request, 'exams.view');
    }

    private function authorizeExamAction(Request $request, string $permission): array
    {
        $user = $request->user();
        abort_unless($user instanceof User && $user->can($permission), 403);

        return [$user, $this->schoolId($request)];
    }

    private function examCapabilities(User $user): array
    {
        return [
            'can_create' => $user->can('exams.create'),
            'can_edit' => $user->can('exams.edit'),
            'can_delete' => $user->can('exams.delete'),
        ];
    }

    private function authorizeMarksView(Request $request): array
    {
        [$user, $schoolId] = $this->authorizeExamView($request);
        abort_unless($user->can('marks.view'), 403);

        return [$user, $schoolId];
    }

    private function authorizeMarksEntry(Request $request): array
    {
        [$user, $schoolId] = $this->authorizeExamView($request);
        abort_unless($user->can('marks.entry'), 403);

        return [$user, $schoolId];
    }

    private function teacherAssignments(User $user, int $schoolId, Exam $exam): ?Collection
    {
        if (! $user->hasRole('teacher')) {
            return null;
        }

        $staff = $this->teacherForSchool($user, $schoolId);
        abort_unless($staff, 403);

        $assignments = Timetable::query()
            ->where('school_id', $schoolId)
            ->where('class_id', $exam->class_id)
            ->where('teacher_id', $staff->id)
            ->get(['subject_id', 'section_id']);
        abort_unless($assignments->isNotEmpty(), 403);

        return $assignments;
    }

    private function teacherForSchool(User $user, int $schoolId): ?Staff
    {
        return Staff::query()
            ->where('school_id', $schoolId)
            ->where('user_id', $user->id)
            ->where('status', 'active')
            ->first(['id']);
    }

    private function subjectsForExam(int $schoolId, Exam $exam, ?Collection $assignments): Collection
    {
        $subjectIds = $assignments?->pluck('subject_id')->unique();

        return Subject::query()
            ->where('school_id', $schoolId)
            ->where('class_id', $exam->class_id)
            ->when($subjectIds !== null, fn (Builder $query) => $query->whereIn('id', $subjectIds))
            ->orderBy('name')
            ->get(['id', 'name', 'code', 'full_marks', 'pass_marks']);
    }

    private function sectionsForExam(int $schoolId, Exam $exam, ?Collection $assignments): Collection
    {
        $sectionIds = $assignments?->pluck('section_id')->filter()->unique();
        $hasAllSections = $assignments?->contains(fn (Timetable $assignment): bool => $assignment->section_id === null) ?? true;

        return Section::query()
            ->where('school_id', $schoolId)
            ->where('class_id', $exam->class_id)
            ->when(
                $sectionIds !== null && ! $hasAllSections,
                fn (Builder $query) => $query->whereIn('id', $sectionIds),
            )
            ->orderBy('name')
            ->get(['id', 'name']);
    }

    private function studentsForExam(
        int $schoolId,
        Exam $exam,
        ?Collection $assignments,
        ?int $sectionId,
    ): Builder {
        $sectionIds = $assignments?->pluck('section_id')->filter()->unique();
        $hasAllSections = $assignments?->contains(fn (Timetable $assignment): bool => $assignment->section_id === null) ?? true;

        return Student::query()
            ->where('school_id', $schoolId)
            ->where('class_id', $exam->class_id)
            ->where('status', 'active')
            ->when($sectionId !== null, fn (Builder $query) => $query->where('section_id', $sectionId))
            ->when(
                $sectionIds !== null && ! $hasAllSections,
                fn (Builder $query) => $query->whereIn('section_id', $sectionIds),
            );
    }

    private function validateSectionFilter(Request $request, int $schoolId, Exam $exam): array
    {
        return $request->validate([
            'section_id' => [
                'sometimes',
                'nullable',
                'integer',
                Rule::exists('sections', 'id')
                    ->where('school_id', $schoolId)
                    ->where('class_id', $exam->class_id)
                    ->whereNull('deleted_at'),
            ],
        ]);
    }

    private function examQuery(int $schoolId): Builder
    {
        return Exam::query()
            ->where('school_id', $schoolId)
            ->whereHas('schoolClass', fn (Builder $query) => $query->where('school_id', $schoolId));
    }

    private function validateExamData(Request $request, int $schoolId): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'type' => ['required', Rule::in(['unit_test', 'mid_term', 'final', 'custom'])],
            'class_id' => [
                'required',
                'integer',
                Rule::exists('classes', 'id')
                    ->where('school_id', $schoolId)
                    ->whereNull('deleted_at'),
            ],
            'start_date' => ['nullable', 'date'],
            'end_date' => ['nullable', 'date', 'after_or_equal:start_date'],
            'status' => ['required', Rule::in(['draft', 'published', 'completed'])],
            'description' => ['nullable', 'string', 'max:500'],
        ]);
    }

    private function presentExam(Exam $exam): array
    {
        return [
            'id' => $exam->id,
            'name' => $exam->name,
            'type' => $exam->type,
            'start_date' => $exam->start_date?->toDateString(),
            'end_date' => $exam->end_date?->toDateString(),
            'status' => $exam->status,
            'description' => $exam->description,
            'class' => $exam->schoolClass ? [
                'id' => $exam->schoolClass->id,
                'name' => $exam->schoolClass->name,
            ] : null,
        ];
    }

    private function presentSubject(Subject $subject): array
    {
        return [
            'id' => $subject->id,
            'name' => $subject->name,
            'code' => $subject->code,
            'full_marks' => (int) $subject->full_marks,
            'pass_marks' => (int) $subject->pass_marks,
        ];
    }

    private function schoolId(Request $request): int
    {
        $schoolId = $request->user()?->school_id;
        abort_unless($schoolId, 403, 'A school context is required for this account.');

        return (int) $schoolId;
    }
}
