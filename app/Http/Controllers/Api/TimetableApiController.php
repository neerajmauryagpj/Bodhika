<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Staff;
use App\Models\Subject;
use App\Models\Student;
use App\Models\Timetable;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\Rule;

class TimetableApiController extends Controller
{
    private const DAYS = [
        'monday',
        'tuesday',
        'wednesday',
        'thursday',
        'friday',
        'saturday',
        'sunday',
    ];

    public function school(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User && $user->can('timetable.view'), 403);
        abort_unless($user->hasRole('school-admin') || $user->hasRole('principal'), 403);

        $schoolId = $this->schoolId($request);
        $sectionRule = Rule::exists('sections', 'id')
            ->where('school_id', $schoolId)
            ->whereNull('deleted_at');
        if ($request->filled('class_id')) {
            $sectionRule->where('class_id', $request->integer('class_id'));
        }

        $filters = $request->validate([
            'class_id' => [
                'sometimes',
                'nullable',
                'integer',
                'required_with:section_id',
                Rule::exists('classes', 'id')
                    ->where('school_id', $schoolId)
                    ->whereNull('deleted_at'),
            ],
            'section_id' => [
                'sometimes',
                'nullable',
                'integer',
                $sectionRule,
            ],
        ]);

        $classId = isset($filters['class_id']) ? (int) $filters['class_id'] : null;
        $sectionId = isset($filters['section_id']) ? (int) $filters['section_id'] : null;
        $classes = SchoolClass::query()
            ->where('school_id', $schoolId)
            ->orderBy('numeric_name')
            ->orderBy('name')
            ->get(['id', 'name']);
        $sections = Section::query()
            ->where('school_id', $schoolId)
            ->when($classId, fn ($query) => $query->where('class_id', $classId))
            ->orderBy('name')
            ->get(['id', 'class_id', 'name']);

        $periods = $classId === null
            ? new Collection()
            : $this->periodQuery($schoolId)
                ->where('class_id', $classId)
                ->when($sectionId !== null, fn ($query) => $query->where('section_id', $sectionId))
                ->get();
        $subjects = $classId === null
            ? collect()
            : Subject::query()
                ->where('school_id', $schoolId)
                ->where('class_id', $classId)
                ->orderBy('name')
                ->get(['id', 'name', 'code']);
        $teachers = $this->teacherOptions($schoolId);

        return response()->json([
            'data' => [
                'classes' => $classes->map(fn (SchoolClass $class): array => [
                    'id' => $class->id,
                    'name' => $class->name,
                ])->values(),
                'sections' => $sections->map(fn (Section $section): array => [
                    'id' => $section->id,
                    'class_id' => $section->class_id,
                    'name' => $section->name,
                ])->values(),
                'subjects' => $subjects->map(fn (Subject $subject): array => [
                    'id' => $subject->id,
                    'name' => $subject->name,
                    'code' => $subject->code,
                ])->values(),
                'teachers' => $teachers,
                'can_manage' => $user->can('timetable.manage'),
                'selected_class_id' => $classId,
                'selected_section_id' => $sectionId,
                'days' => $this->groupPeriods($periods, includeClass: true, includeTeacher: true),
            ],
            'message' => 'Timetable loaded.',
        ]);
    }

    public function teachers(Request $request): JsonResponse
    {
        $this->authorizeSchoolScheduleView($request);
        $teachers = $this->teacherOptions($this->schoolId($request));

        return response()->json([
            'data' => ['teachers' => $teachers],
            'message' => 'Teacher schedule options loaded.',
        ]);
    }

    public function teacherSchedule(Request $request, int $teacherId): JsonResponse
    {
        $this->authorizeSchoolScheduleView($request);
        $schoolId = $this->schoolId($request);
        $teacher = Staff::query()
            ->where('school_id', $schoolId)
            ->where('status', 'active')
            ->findOrFail($teacherId, ['id', 'first_name', 'last_name', 'emp_id']);
        $periods = $this->periodQuery($schoolId)
            ->where('teacher_id', $teacher->id)
            ->get();

        return response()->json([
            'data' => [
                'teacher' => [
                    'id' => $teacher->id,
                    'full_name' => $teacher->full_name,
                    'employee_id' => $teacher->emp_id,
                    'period_count' => $periods->count(),
                ],
                'days' => $this->groupPeriods($periods, includeClass: true),
            ],
            'message' => 'Teacher schedule loaded.',
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $schoolId = $this->authorizeScheduleManage($request);
        $data = $this->validatePeriod($request, $schoolId);
        $slot = $this->slotQuery($schoolId, $data)->first();
        $this->assertTeacherAvailable($schoolId, $data, $slot?->id);

        if ($slot) {
            $slot->fill($data)->save();
            $created = false;
        } else {
            $slot = Timetable::create($data + ['school_id' => $schoolId]);
            $created = true;
        }

        return response()->json([
            'data' => ['id' => $slot->id, 'created' => $created],
            'message' => $created ? 'Timetable period created.' : 'Timetable period updated.',
        ], $created ? 201 : 200);
    }

    public function update(Request $request, int $periodId): JsonResponse
    {
        $schoolId = $this->authorizeScheduleManage($request);
        $period = Timetable::query()
            ->where('school_id', $schoolId)
            ->findOrFail($periodId);
        $data = $this->validatePeriod($request, $schoolId);

        $slotConflict = $this->slotQuery($schoolId, $data)
            ->where('id', '<>', $period->id)
            ->exists();
        if ($slotConflict) {
            throw ValidationException::withMessages([
                'start_time' => 'Another period already uses this class, section, day, and start time.',
            ]);
        }

        $this->assertTeacherAvailable($schoolId, $data, $period->id);
        $period->fill($data)->save();

        return response()->json([
            'data' => ['id' => $period->id],
            'message' => 'Timetable period updated.',
        ]);
    }

    public function destroy(Request $request, int $periodId): JsonResponse
    {
        $schoolId = $this->authorizeScheduleManage($request);
        $period = Timetable::query()
            ->where('school_id', $schoolId)
            ->findOrFail($periodId);
        $period->delete();

        return response()->json([
            'data' => ['id' => $periodId],
            'message' => 'Timetable period removed.',
        ]);
    }

    public function teacher(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User && $user->can('timetable.view'), 403);
        $schoolId = $this->schoolId($request);
        $staff = Staff::query()
            ->where('school_id', $schoolId)
            ->where('user_id', $user->id)
            ->first(['id', 'first_name', 'last_name']);

        if (! $staff) {
            return response()->json([
                'data' => [
                    'linked' => false,
                    'teacher' => null,
                    'days' => $this->emptyDays(),
                ],
                'message' => 'No staff record is linked to this account.',
            ]);
        }

        $periods = $this->periodQuery($schoolId)
            ->where('teacher_id', $staff->id)
            ->get();

        return response()->json([
            'data' => [
                'linked' => true,
                'teacher' => [
                    'id' => $staff->id,
                    'full_name' => $staff->full_name,
                ],
                'days' => $this->groupPeriods($periods, includeClass: true),
            ],
            'message' => 'Timetable loaded.',
        ]);
    }

    public function student(Request $request): JsonResponse
    {
        $schoolId = $this->schoolId($request);
        $student = Student::query()
            ->where('school_id', $schoolId)
            ->where('user_id', $request->user()->id)
            ->with(['schoolClass:id,name', 'section:id,name'])
            ->first();

        if (! $student) {
            return response()->json([
                'data' => [
                    'linked' => false,
                    'student' => null,
                    'days' => $this->emptyDays(),
                ],
                'message' => 'No student record is linked to this account.',
            ]);
        }

        $periods = $this->periodQuery($schoolId)
            ->where('class_id', $student->class_id)
            ->where('section_id', $student->section_id)
            ->get();

        return response()->json([
            'data' => [
                'linked' => true,
                'student' => [
                    'id' => $student->id,
                    'full_name' => $student->full_name,
                    'class' => $student->schoolClass?->name,
                    'section' => $student->section?->name,
                ],
                'days' => $this->groupPeriods($periods),
            ],
            'message' => 'Timetable loaded.',
        ]);
    }

    private function periodQuery(int $schoolId)
    {
        return Timetable::query()
            ->where('school_id', $schoolId)
            ->with([
                'schoolClass:id,name',
                'section:id,name',
                'subject:id,name',
                'teacher:id,first_name,last_name',
            ])
            ->orderBy('start_time');
    }

    private function teacherOptions(int $schoolId): array
    {
        $periodCounts = Timetable::query()
            ->where('school_id', $schoolId)
            ->whereNotNull('teacher_id')
            ->selectRaw('teacher_id, COUNT(*) AS period_count')
            ->groupBy('teacher_id')
            ->pluck('period_count', 'teacher_id');

        return Staff::query()
            ->where('school_id', $schoolId)
            ->where('status', 'active')
            ->orderBy('first_name')
            ->orderBy('last_name')
            ->get(['id', 'first_name', 'last_name', 'emp_id'])
            ->map(fn (Staff $teacher): array => [
                'id' => $teacher->id,
                'full_name' => $teacher->full_name,
                'employee_id' => $teacher->emp_id,
                'period_count' => (int) ($periodCounts[$teacher->id] ?? 0),
            ])
            ->values()
            ->all();
    }

    private function authorizeSchoolScheduleView(Request $request): User
    {
        $user = $request->user();
        abort_unless(
            $user instanceof User
                && $user->can('timetable.view')
                && ($user->hasRole('school-admin') || $user->hasRole('principal')),
            403,
        );

        return $user;
    }

    private function authorizeScheduleManage(Request $request): int
    {
        $user = $request->user();
        abort_unless($user instanceof User && $user->can('timetable.manage'), 403);

        return $this->schoolId($request);
    }

    private function validatePeriod(Request $request, int $schoolId): array
    {
        $sectionRule = Rule::exists('sections', 'id')
            ->where('school_id', $schoolId)
            ->where('class_id', $request->input('class_id'))
            ->whereNull('deleted_at');
        $subjectRule = Rule::exists('subjects', 'id')
            ->where('school_id', $schoolId)
            ->where('class_id', $request->input('class_id'))
            ->whereNull('deleted_at');
        $teacherRule = Rule::exists('staff', 'id')
            ->where('school_id', $schoolId)
            ->where('status', 'active')
            ->whereNull('deleted_at');

        return $request->validate([
            'class_id' => [
                'required',
                'integer',
                Rule::exists('classes', 'id')
                    ->where('school_id', $schoolId)
                    ->whereNull('deleted_at'),
            ],
            'section_id' => ['nullable', 'integer', $sectionRule],
            'subject_id' => ['required', 'integer', $subjectRule],
            'teacher_id' => ['nullable', 'integer', $teacherRule],
            'day_of_week' => ['required', Rule::in(self::DAYS)],
            'start_time' => ['required', 'date_format:H:i'],
            'end_time' => ['required', 'date_format:H:i', 'after:start_time'],
            'room' => ['nullable', 'string', 'max:50'],
            'notes' => ['nullable', 'string', 'max:200'],
        ]);
    }

    private function slotQuery(int $schoolId, array $data)
    {
        return Timetable::query()
            ->where('school_id', $schoolId)
            ->where('class_id', $data['class_id'])
            ->when(
                $data['section_id'] ?? null,
                fn ($query, $sectionId) => $query->where('section_id', $sectionId),
                fn ($query) => $query->whereNull('section_id'),
            )
            ->where('day_of_week', $data['day_of_week'])
            ->where('start_time', $data['start_time']);
    }

    private function assertTeacherAvailable(int $schoolId, array $data, ?int $ignorePeriodId): void
    {
        if (empty($data['teacher_id'])) {
            return;
        }

        $hasConflict = Timetable::query()
            ->where('school_id', $schoolId)
            ->where('teacher_id', $data['teacher_id'])
            ->where('day_of_week', $data['day_of_week'])
            ->where('start_time', $data['start_time'])
            ->when(
                $ignorePeriodId,
                fn ($query) => $query->where('id', '<>', $ignorePeriodId),
            )
            ->exists();
        if ($hasConflict) {
            throw ValidationException::withMessages([
                'teacher_id' => 'This teacher already has a class at this time.',
            ]);
        }
    }

    private function groupPeriods(
        Collection $periods,
        bool $includeClass = false,
        bool $includeTeacher = false,
    ): array {
        return collect(self::DAYS)->map(function (string $day) use (
            $periods,
            $includeClass,
            $includeTeacher,
        ): array {
            $dayPeriods = $periods
                ->where('day_of_week', $day)
                ->values()
                ->map(function (Timetable $period) use ($includeClass, $includeTeacher): array {
                    $data = [
                        'id' => $period->id,
                        'day_of_week' => $period->day_of_week,
                        'class_id' => $period->class_id,
                        'section_id' => $period->section_id,
                        'subject_id' => $period->subject_id,
                        'teacher_id' => $period->teacher_id,
                        'subject' => $period->subject?->name,
                        'start_time' => substr((string) $period->start_time, 0, 5),
                        'end_time' => substr((string) $period->end_time, 0, 5),
                        'room' => $period->room,
                        'notes' => $period->notes,
                    ];

                    if ($includeClass) {
                        $data['class'] = $period->schoolClass?->name;
                        $data['section'] = $period->section?->name;
                    }

                    if ($includeTeacher) {
                        $data['teacher'] = $period->teacher
                            ? $period->teacher->full_name
                            : null;
                    }

                    return $data;
                });

            return [
                'day_of_week' => $day,
                'periods' => $dayPeriods,
            ];
        })->all();
    }

    private function emptyDays(): array
    {
        return collect(self::DAYS)
            ->map(fn (string $day): array => ['day_of_week' => $day, 'periods' => []])
            ->all();
    }

    private function schoolId(Request $request): int
    {
        $schoolId = $request->user()?->school_id;
        abort_unless($schoolId, 403, 'A school context is required for this account.');

        return (int) $schoolId;
    }
}
