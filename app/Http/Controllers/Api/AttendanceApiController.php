<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Attendance;
use App\Models\Department;
use App\Models\Guardian;
use App\Models\Holiday;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Staff;
use App\Models\Student;
use App\Models\Timetable;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class AttendanceApiController extends Controller
{
    public function staffRoster(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User && $user->can('attendance.view'), 403);
        $schoolId = $this->schoolId($request);

        $filters = $request->validate([
            'date' => ['sometimes', 'date_format:Y-m-d'],
            'department_id' => [
                'sometimes',
                'nullable',
                'integer',
                Rule::exists('departments', 'id')
                    ->where('school_id', $schoolId)
                    ->whereNull('deleted_at'),
            ],
        ]);
        $date = $filters['date'] ?? today()->toDateString();
        $departmentId = isset($filters['department_id'])
            ? (int) $filters['department_id']
            : null;

        $departments = Department::query()
            ->where('school_id', $schoolId)
            ->orderBy('name')
            ->get(['id', 'name']);
        $staff = Staff::query()
            ->where('school_id', $schoolId)
            ->where('status', 'active')
            ->when($departmentId !== null, fn ($query) => $query->where('department_id', $departmentId))
            ->with(['department:id,name', 'designation:id,name'])
            ->orderBy('first_name')
            ->orderBy('last_name')
            ->get(['id', 'first_name', 'last_name', 'emp_id', 'department_id', 'designation_id']);
        $attendance = $staff->isEmpty()
            ? collect()
            : Attendance::query()
                ->where('school_id', $schoolId)
                ->whereDate('date', $date)
                ->where('attendable_type', Staff::class)
                ->whereIn('attendable_id', $staff->modelKeys())
                ->get(['attendable_id', 'status', 'remarks'])
                ->keyBy('attendable_id');

        return response()->json([
            'data' => [
                'date' => $date,
                'department_id' => $departmentId,
                'can_mark' => $user->can('attendance.mark'),
                'departments' => $departments->map(fn (Department $department): array => [
                    'id' => $department->id,
                    'name' => $department->name,
                ])->values(),
                'staff' => $staff->map(function (Staff $member) use ($attendance): array {
                    $record = $attendance->get($member->id);

                    return [
                        'id' => $member->id,
                        'full_name' => $member->full_name,
                        'employee_id' => $member->emp_id,
                        'department' => $member->department ? [
                            'id' => $member->department->id,
                            'name' => $member->department->name,
                        ] : null,
                        'designation' => $member->designation?->name,
                        'attendance' => $record ? [
                            'status' => $record->status,
                            'remarks' => $record->remarks,
                        ] : null,
                    ];
                })->values(),
            ],
            'message' => 'Staff attendance roster loaded.',
        ]);
    }

    public function staffStore(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User && $user->can('attendance.mark'), 403);
        $schoolId = $this->schoolId($request);

        $staffRule = Rule::exists('staff', 'id')
            ->where('school_id', $schoolId)
            ->where('status', 'active')
            ->whereNull('deleted_at');
        $data = $request->validate([
            'date' => ['required', 'date_format:Y-m-d'],
            'records' => ['required', 'array', 'min:1'],
            'records.*' => ['required', 'array:staff_id,status,remarks'],
            'records.*.staff_id' => ['required', 'integer', 'distinct', $staffRule],
            'records.*.status' => ['required', Rule::in(['present', 'absent', 'late', 'half_day'])],
            'records.*.remarks' => ['nullable', 'string', 'max:200'],
        ]);

        DB::transaction(function () use ($data, $schoolId): void {
            foreach ($data['records'] as $record) {
                $attendance = Attendance::query()
                    ->where('school_id', $schoolId)
                    ->whereDate('date', $data['date'])
                    ->where('attendable_type', Staff::class)
                    ->where('attendable_id', $record['staff_id'])
                    ->first();

                if ($attendance) {
                    $attendance->update([
                        'status' => $record['status'],
                        'remarks' => $record['remarks'] ?? null,
                    ]);

                    continue;
                }

                Attendance::create([
                    'school_id' => $schoolId,
                    'date' => $data['date'],
                    'attendable_type' => Staff::class,
                    'attendable_id' => $record['staff_id'],
                    'status' => $record['status'],
                    'remarks' => $record['remarks'] ?? null,
                ]);
            }
        });

        return response()->json([
            'data' => [
                'date' => $data['date'],
                'saved_count' => count($data['records']),
            ],
            'message' => 'Staff attendance saved.',
        ]);
    }

    public function roster(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User && $user->can('attendance.view'), 403);
        $schoolId = $this->schoolId($request);
        $sectionRule = Rule::exists('sections', 'id')
            ->where('school_id', $schoolId)
            ->whereNull('deleted_at');
        if ($request->filled('class_id')) {
            $sectionRule->where('class_id', $request->integer('class_id'));
        }

        $filters = $request->validate([
            'date' => ['sometimes', 'date_format:Y-m-d'],
            'class_id' => [
                'sometimes',
                'nullable',
                'integer',
                'required_with:section_id',
                Rule::exists('classes', 'id')
                    ->where('school_id', $schoolId)
                    ->whereNull('deleted_at'),
            ],
            'section_id' => ['sometimes', 'nullable', 'integer', $sectionRule],
        ]);
        $date = $filters['date'] ?? today()->toDateString();
        $classId = isset($filters['class_id']) ? (int) $filters['class_id'] : null;
        $sectionId = isset($filters['section_id']) ? (int) $filters['section_id'] : null;
        $assignments = $this->attendanceAssignments($user, $schoolId);
        $students = new EloquentCollection();
        $class = null;
        $section = null;

        if ($classId !== null) {
            $assignment = collect($assignments)->firstWhere('class_id', $classId);
            abort_unless($assignment, 403, 'This class is not assigned to your account.');
            $this->assertPlacement($user, $assignment, $sectionId);

            $class = SchoolClass::query()
                ->where('school_id', $schoolId)
                ->findOrFail($classId);
            if ($sectionId !== null) {
                $section = Section::query()
                    ->where('school_id', $schoolId)
                    ->where('class_id', $classId)
                    ->findOrFail($sectionId);
            }

            $students = Student::query()
                ->where('school_id', $schoolId)
                ->where('class_id', $classId)
                ->when($sectionId !== null, fn ($query) => $query->where('section_id', $sectionId))
                ->where('status', 'active')
                ->with('section:id,name')
                ->orderBy('roll_no')
                ->orderBy('first_name')
                ->get(['id', 'first_name', 'last_name', 'roll_no', 'section_id']);
        }

        $attendance = $students->isEmpty()
            ? collect()
            : Attendance::query()
                ->where('school_id', $schoolId)
                ->whereDate('date', $date)
                ->where('attendable_type', Student::class)
                ->whereIn('attendable_id', $students->modelKeys())
                ->get(['attendable_id', 'status', 'remarks'])
                ->keyBy('attendable_id');

        $holidayNames = Holiday::query()
            ->where('school_id', $schoolId)
            ->whereDate('date', $date)
            ->orderBy('name')
            ->pluck('name')
            ->values();

        return response()->json([
            'data' => [
                'date' => $date,
                'holiday_names' => $holidayNames,
                'assignments' => $assignments,
                'selected_class' => $class ? [
                    'id' => $class->id,
                    'name' => $class->name,
                ] : null,
                'selected_section' => $section ? [
                    'id' => $section->id,
                    'name' => $section->name,
                ] : null,
                'students' => $students->map(function (Student $student) use ($attendance): array {
                    $record = $attendance->get($student->id);

                    return [
                        'id' => $student->id,
                        'full_name' => $student->full_name,
                        'roll_no' => $student->roll_no,
                        'section' => $student->section ? [
                            'id' => $student->section->id,
                            'name' => $student->section->name,
                        ] : null,
                        'attendance' => $record ? [
                            'status' => $record->status,
                            'remarks' => $record->remarks,
                        ] : null,
                    ];
                })->values(),
            ],
            'message' => 'Attendance roster loaded.',
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User && $user->can('attendance.mark'), 403);
        $schoolId = $this->schoolId($request);

        $sectionRule = Rule::exists('sections', 'id')
            ->where('school_id', $schoolId)
            ->where('class_id', $request->input('class_id'))
            ->whereNull('deleted_at');
        $studentRule = Rule::exists('students', 'id')
            ->where('school_id', $schoolId)
            ->where('class_id', $request->input('class_id'))
            ->where('status', 'active')
            ->whereNull('deleted_at');
        if ($request->filled('section_id')) {
            $studentRule->where('section_id', $request->integer('section_id'));
        }

        $data = $request->validate([
            'date' => ['required', 'date_format:Y-m-d'],
            'class_id' => [
                'required',
                'integer',
                Rule::exists('classes', 'id')
                    ->where('school_id', $schoolId)
                    ->whereNull('deleted_at'),
            ],
            'section_id' => ['nullable', 'integer', $sectionRule],
            'records' => ['required', 'array', 'min:1'],
            'records.*' => ['required', 'array:student_id,status,remarks'],
            'records.*.student_id' => ['required', 'integer', 'distinct', $studentRule],
            'records.*.status' => ['required', Rule::in(['present', 'absent', 'late', 'half_day', 'leave'])],
            'records.*.remarks' => ['nullable', 'string', 'max:200'],
        ]);

        $assignments = $this->attendanceAssignments($user, $schoolId);
        $assignment = collect($assignments)->firstWhere('class_id', (int) $data['class_id']);
        abort_unless($assignment, 403, 'This class is not assigned to your account.');
        $sectionId = isset($data['section_id']) ? (int) $data['section_id'] : null;
        $this->assertPlacement($user, $assignment, $sectionId);

        DB::transaction(function () use ($data, $schoolId): void {
            foreach ($data['records'] as $record) {
                Attendance::updateOrCreate(
                    [
                        'school_id' => $schoolId,
                        'date' => $data['date'],
                        'attendable_type' => Student::class,
                        'attendable_id' => $record['student_id'],
                    ],
                    [
                        'status' => $record['status'],
                        'remarks' => $record['remarks'] ?? null,
                    ],
                );
            }
        });

        return response()->json([
            'data' => [
                'date' => $data['date'],
                'saved_count' => count($data['records']),
            ],
            'message' => 'Attendance saved.',
        ]);
    }

    public function studentHistory(Request $request): JsonResponse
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
                    'months' => [],
                ],
                'message' => 'No student record is linked to this account.',
            ]);
        }

        return response()->json([
            'data' => [
                'linked' => true,
                'student' => $this->studentSummary($student),
                'months' => $this->monthlyHistory(
                    new EloquentCollection([$student]),
                    $schoolId,
                    6,
                )[$student->id],
            ],
            'message' => 'Attendance history loaded.',
        ]);
    }

    public function parentHistory(Request $request): JsonResponse
    {
        $schoolId = $this->schoolId($request);
        $guardian = Guardian::query()
            ->where('school_id', $schoolId)
            ->where('user_id', $request->user()->id)
            ->with([
                'students' => fn ($query) => $query
                    ->where('school_id', $schoolId)
                    ->with(['schoolClass:id,name', 'section:id,name']),
            ])
            ->first();

        if (! $guardian) {
            return response()->json([
                'data' => [
                    'linked' => false,
                    'children' => [],
                ],
                'message' => 'No guardian record is linked to this account.',
            ]);
        }

        $students = $guardian->students;
        $monthsByStudent = $this->monthlyHistory($students, $schoolId, 3);

        return response()->json([
            'data' => [
                'linked' => true,
                'children' => $students->map(fn (Student $student): array => [
                    ...$this->studentSummary($student),
                    'months' => $monthsByStudent[$student->id] ?? [],
                ])->values(),
            ],
            'message' => 'Children attendance history loaded.',
        ]);
    }

    private function attendanceAssignments(User $user, int $schoolId): array
    {
        $teacherAssignments = null;
        if ($user->hasRole('teacher')) {
            $staffId = Staff::query()
                ->where('school_id', $schoolId)
                ->where('user_id', $user->id)
                ->value('id');

            if (! $staffId) {
                return [];
            }

            $teacherAssignments = Timetable::query()
                ->where('school_id', $schoolId)
                ->where('teacher_id', $staffId)
                ->get(['class_id', 'section_id'])
                ->groupBy('class_id');
            if ($teacherAssignments->isEmpty()) {
                return [];
            }
        }

        $classQuery = SchoolClass::query()->where('school_id', $schoolId);
        if ($teacherAssignments !== null) {
            $classQuery->whereIn('id', $teacherAssignments->keys());
        }
        $classes = $classQuery
            ->orderBy('numeric_name')
            ->orderBy('name')
            ->get(['id', 'name']);
        $sections = $classes->isEmpty()
            ? new EloquentCollection()
            : Section::query()
                ->where('school_id', $schoolId)
                ->whereIn('class_id', $classes->modelKeys())
                ->orderBy('name')
                ->get(['id', 'class_id', 'name'])
                ->groupBy('class_id');

        return $classes->map(function (SchoolClass $class) use (
            $sections,
            $teacherAssignments,
        ): array {
            $assignedRows = $teacherAssignments?->get($class->id);
            $allowAllSections = $teacherAssignments === null
                || $assignedRows->contains(fn (Timetable $row): bool => $row->section_id === null);
            $assignedSectionIds = $assignedRows?->pluck('section_id')
                ->filter()
                ->unique()
                ->map(fn ($id): int => (int) $id)
                ->all() ?? [];
            $classSections = $sections->get($class->id, collect());

            if (! $allowAllSections) {
                $classSections = $classSections
                    ->whereIn('id', $assignedSectionIds)
                    ->values();
            }

            return [
                'class_id' => $class->id,
                'class_name' => $class->name,
                'allow_all_sections' => $allowAllSections,
                'sections' => $classSections->map(fn (Section $section): array => [
                    'id' => $section->id,
                    'name' => $section->name,
                ])->values()->all(),
            ];
        })->values()->all();
    }

    private function assertPlacement(User $user, array $assignment, ?int $sectionId): void
    {
        if (! $user->hasRole('teacher')) {
            return;
        }

        if (! $assignment['allow_all_sections'] && $sectionId === null) {
            throw ValidationException::withMessages([
                'section_id' => ['Select an assigned section.'],
            ]);
        }

        if ($sectionId !== null) {
            $allowedSectionIds = array_column($assignment['sections'], 'id');
            abort_unless(in_array($sectionId, $allowedSectionIds, true), 403);
        }
    }

    private function monthlyHistory(
        EloquentCollection $students,
        int $schoolId,
        int $monthCount,
    ): array {
        if ($students->isEmpty()) {
            return [];
        }

        $currentMonth = now()->startOfMonth();
        $firstMonth = $currentMonth->copy()->subMonths($monthCount - 1);
        $studentIds = $students->modelKeys();
        $attendanceByStudent = Attendance::query()
            ->where('school_id', $schoolId)
            ->where('attendable_type', Student::class)
            ->whereIn('attendable_id', $studentIds)
            ->whereBetween('date', [
                $firstMonth->toDateString(),
                $currentMonth->copy()->endOfMonth()->toDateString(),
            ])
            ->orderBy('date')
            ->get(['attendable_id', 'date', 'status'])
            ->groupBy('attendable_id');
        $holidayNamesByDate = Holiday::query()
            ->where('school_id', $schoolId)
            ->whereBetween('date', [
                $firstMonth->toDateString(),
                $currentMonth->copy()->endOfMonth()->toDateString(),
            ])
            ->orderBy('name')
            ->get(['date', 'name'])
            ->groupBy(fn (Holiday $holiday): string => $holiday->date->toDateString())
            ->map(fn (Collection $holidays): array => $holidays->pluck('name')->all());

        $history = [];
        foreach ($students as $student) {
            $studentRecords = $attendanceByStudent->get($student->id, collect());
            $months = [];

            for ($offset = 0; $offset < $monthCount; $offset++) {
                $month = $currentMonth->copy()->subMonths($offset);
                $monthKey = $month->format('Y-m');
                $monthRecords = $studentRecords
                    ->filter(fn (Attendance $record): bool => $record->date->format('Y-m') === $monthKey)
                    ->values();
                $calendarByDate = [];

                foreach ($holidayNamesByDate as $date => $names) {
                    if (substr((string) $date, 0, 7) === $monthKey) {
                        $calendarByDate[$date] = [
                            'date' => $date,
                            'status' => 'holiday',
                            'holiday_names' => $names,
                        ];
                    }
                }
                foreach ($monthRecords as $record) {
                    $date = $record->date->toDateString();
                    $calendarByDate[$date] = [
                        'date' => $date,
                        'status' => $record->status,
                    ];
                }
                ksort($calendarByDate);

                $total = $monthRecords->count();
                $present = $monthRecords->where('status', 'present')->count();
                $months[] = [
                    'month' => $monthKey,
                    'label' => $month->format('M Y'),
                    'total' => $total,
                    'present' => $present,
                    'absent' => $monthRecords->where('status', 'absent')->count(),
                    'late' => $monthRecords->where('status', 'late')->count(),
                    'half_day' => $monthRecords->where('status', 'half_day')->count(),
                    'leave' => $monthRecords->where('status', 'leave')->count(),
                    'percentage' => $total ? (int) round($present / $total * 100) : 0,
                    'calendar' => array_values($calendarByDate),
                ];
            }

            $history[$student->id] = $months;
        }

        return $history;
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

    private function schoolId(Request $request): int
    {
        $schoolId = $request->user()?->school_id;
        abort_unless($schoolId, 403, 'A school context is required for this account.');

        return (int) $schoolId;
    }
}
