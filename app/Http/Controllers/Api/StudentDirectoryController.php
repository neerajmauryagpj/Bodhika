<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Guardian;
use App\Models\Staff;
use App\Models\Student;
use App\Models\Timetable;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class StudentDirectoryController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless($user && $user->can('students.view'), 403);
        $schoolId = $this->schoolId($request);
        $sectionRule = Rule::exists('sections', 'id')->where('school_id', $schoolId);
        if ($request->filled('class_id')) {
            $sectionRule->where('class_id', $request->integer('class_id'));
        }

        $filters = $request->validate([
            'search' => ['sometimes', 'nullable', 'string', 'max:100'],
            'class_id' => [
                'sometimes',
                'nullable',
                'integer',
                Rule::exists('classes', 'id')->where('school_id', $schoolId),
            ],
            'section_id' => [
                'sometimes',
                'nullable',
                'integer',
                $sectionRule,
            ],
            'status' => ['sometimes', 'nullable', Rule::in(['active', 'alumni', 'transferred', 'inactive'])],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $query = Student::query()
            ->where('school_id', $schoolId)
            ->select([
                'students.id',
                'students.school_id',
                'students.class_id',
                'students.section_id',
                'students.admission_no',
                'students.roll_no',
                'students.first_name',
                'students.last_name',
                'students.status',
                'students.photo',
            ])
            ->with([
                'schoolClass:id,name',
                'section:id,name',
            ]);

        $this->applyTeacherAssignments($query, $user, $schoolId);

        $search = trim($filters['search'] ?? '');
        if ($search !== '') {
            $query->where(function (Builder $builder) use ($search): void {
                $builder->where('first_name', 'like', '%' . $search . '%')
                    ->orWhere('last_name', 'like', '%' . $search . '%')
                    ->orWhere('admission_no', 'like', '%' . $search . '%');
            });
        }

        $query->when($filters['class_id'] ?? null, fn (Builder $builder, int $classId) => $builder->where('class_id', $classId))
            ->when($filters['section_id'] ?? null, fn (Builder $builder, int $sectionId) => $builder->where('section_id', $sectionId))
            ->when($filters['status'] ?? null, fn (Builder $builder, string $status) => $builder->where('status', $status))
            ->latest();

        $perPage = $request->integer('per_page', 20);
        $paginator = $query->paginate($perPage)->appends($filters);

        return $this->paginatedResponse(
            $paginator,
            fn (Student $student): array => $this->studentSummary($student),
            'Students loaded.',
        );
    }

    public function show(Request $request, int $studentId): JsonResponse
    {
        $user = $request->user();
        abort_unless($user && $user->can('students.view'), 403);
        $schoolId = $this->schoolId($request);
        $student = $this->studentDetailQuery($schoolId, $user)->findOrFail($studentId);

        return response()->json([
            'data' => $this->studentDetail($student, $user),
            'message' => 'Student loaded.',
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $user = $this->authorizePermission($request, 'students.create');
        $schoolId = $this->schoolId($request);
        $data = $request->validate($this->inputRules($request, $schoolId));
        abort_unless(
            $this->teacherCanAccessPlacement(
                $user,
                $schoolId,
                (int) $data['class_id'],
                isset($data['section_id']) ? (int) $data['section_id'] : null,
            ),
            403,
        );

        $student = DB::transaction(function () use ($data, $schoolId): Student {
            $guardian = Guardian::create([
                ...$data['guardian'],
                'school_id' => $schoolId,
            ]);

            return Student::create([
                ...collect($data)->except('guardian')->toArray(),
                'guardian_id' => $guardian->id,
                'school_id' => $schoolId,
            ]);
        });

        $student = $this->studentDetailQuery($schoolId, $user)->findOrFail($student->id);

        return response()->json([
            'data' => $this->studentDetail($student, $user),
            'message' => 'Student created.',
        ], 201);
    }

    public function update(Request $request, int $studentId): JsonResponse
    {
        $user = $this->authorizePermission($request, 'students.edit');
        $schoolId = $this->schoolId($request);
        $student = $this->studentDetailQuery($schoolId, $user)->findOrFail($studentId);
        $data = $request->validate($this->inputRules($request, $schoolId));
        abort_unless(
            $this->teacherCanAccessPlacement(
                $user,
                $schoolId,
                (int) $data['class_id'],
                isset($data['section_id']) ? (int) $data['section_id'] : null,
            ),
            403,
        );

        DB::transaction(function () use ($data, $student, $schoolId): void {
            $student->update(collect($data)->except('guardian')->toArray());

            if ($student->guardian) {
                $student->guardian->update($data['guardian']);

                return;
            }

            $guardian = Guardian::create([
                ...$data['guardian'],
                'school_id' => $schoolId,
            ]);
            $student->update(['guardian_id' => $guardian->id]);
        });

        $student = $this->studentDetailQuery($schoolId, $user)->findOrFail($studentId);

        return response()->json([
            'data' => $this->studentDetail($student, $user),
            'message' => 'Student updated.',
        ]);
    }

    public function destroy(Request $request, int $studentId): JsonResponse
    {
        $user = $this->authorizePermission($request, 'students.delete');
        $student = $this->studentDetailQuery($this->schoolId($request), $user)
            ->findOrFail($studentId);
        $student->delete();

        return response()->json([
            'data' => null,
            'message' => 'Student removed.',
        ]);
    }

    private function studentDetailQuery(int $schoolId, User $user): Builder
    {
        $fields = [
            'id',
            'school_id',
            'class_id',
            'section_id',
            'admission_no',
            'roll_no',
            'first_name',
            'last_name',
            'status',
            'photo',
        ];
        if ($user->can('students.edit')) {
            $fields = [
                ...$fields,
                'guardian_id',
                'gender',
                'date_of_birth',
                'blood_group',
                'religion',
                'nationality',
                'phone',
                'email',
                'address',
                'category',
                'admission_date',
                'previous_school',
            ];
        }

        $query = Student::query()
            ->where('school_id', $schoolId)
            ->select($fields)
            ->with([
                'schoolClass:id,name',
                'section:id,name',
            ]);
        if ($user->can('students.edit')) {
            $query->with('guardian');
        }

        $this->applyTeacherAssignments($query, $user, $schoolId);

        return $query;
    }

    private function applyTeacherAssignments(Builder $query, User $user, int $schoolId): void
    {
        if (! $user->hasRole('teacher')) {
            return;
        }

        $staffId = Staff::query()
            ->where('school_id', $schoolId)
            ->where('user_id', $user->id)
            ->value('id');

        if (! $staffId) {
            $query->whereKey([]);

            return;
        }

        $assignments = Timetable::query()
            ->where('school_id', $schoolId)
            ->where('teacher_id', $staffId)
            ->get(['class_id', 'section_id']);

        if ($assignments->isEmpty()) {
            $query->whereKey([]);

            return;
        }

        $query->where(function (Builder $builder) use ($assignments): void {
            foreach ($assignments->groupBy('class_id') as $classId => $classAssignments) {
                if ($classAssignments->contains(fn (Timetable $assignment) => $assignment->section_id === null)) {
                    $builder->orWhere('class_id', $classId);

                    continue;
                }

                $sectionIds = $classAssignments
                    ->pluck('section_id')
                    ->filter()
                    ->unique()
                    ->values();

                if ($sectionIds->isNotEmpty()) {
                    $builder->orWhere(fn (Builder $classQuery) => $classQuery
                        ->where('class_id', $classId)
                        ->whereIn('section_id', $sectionIds));
                }
            }
        });
    }

    private function studentSummary(Student $student): array
    {
        return [
            'id' => $student->id,
            'full_name' => $student->full_name,
            'admission_no' => $student->admission_no,
            'roll_no' => $student->roll_no,
            'status' => $student->status,
            'photo_url' => $student->photo_url,
            'school_class' => $student->schoolClass
                ? ['id' => $student->schoolClass->id, 'name' => $student->schoolClass->name]
                : null,
            'section' => $student->section
                ? ['id' => $student->section->id, 'name' => $student->section->name]
                : null,
        ];
    }

    private function studentDetail(Student $student, User $user): array
    {
        $data = $this->studentSummary($student);

        if ($user->can('students.edit')) {
            $data += [
                'first_name' => $student->first_name,
                'last_name' => $student->last_name,
                'gender' => $student->gender,
                'date_of_birth' => $student->date_of_birth?->toDateString(),
                'blood_group' => $student->blood_group,
                'religion' => $student->religion,
                'nationality' => $student->nationality,
                'phone' => $student->phone,
                'email' => $student->email,
                'address' => $student->address,
                'category' => $student->category,
                'admission_date' => $student->admission_date?->toDateString(),
                'previous_school' => $student->previous_school,
                'guardian' => $student->guardian ? [
                    'name' => $student->guardian->name,
                    'relation' => $student->guardian->relation,
                    'phone' => $student->guardian->phone,
                    'email' => $student->guardian->email,
                    'occupation' => $student->guardian->occupation,
                    'address' => $student->guardian->address,
                ] : null,
            ];
        }

        return $data;
    }

    private function paginatedResponse(
        LengthAwarePaginator $paginator,
        callable $present,
        string $message,
    ): JsonResponse {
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
            'message' => $message,
        ]);
    }

    private function schoolId(Request $request): int
    {
        $schoolId = $request->user()?->school_id;
        abort_unless($schoolId, 403, 'A school context is required for this account.');

        return (int) $schoolId;
    }

    private function authorizePermission(Request $request, string $permission): User
    {
        $user = $request->user();
        abort_unless($user instanceof User && $user->can($permission), 403);

        return $user;
    }

    private function inputRules(Request $request, int $schoolId): array
    {
        $sectionRule = Rule::exists('sections', 'id')
            ->where('school_id', $schoolId)
            ->where('class_id', $request->input('class_id'))
            ->whereNull('deleted_at');

        return [
            'first_name' => ['required', 'string', 'max:100'],
            'last_name' => ['nullable', 'string', 'max:100'],
            'gender' => ['required', Rule::in(['male', 'female', 'other'])],
            'date_of_birth' => ['nullable', 'date'],
            'blood_group' => ['nullable', 'string', 'max:5'],
            'religion' => ['nullable', 'string', 'max:50'],
            'nationality' => ['nullable', 'string', 'max:50'],
            'phone' => ['nullable', 'string', 'max:20'],
            'email' => ['nullable', 'email', 'max:150'],
            'address' => ['nullable', 'string', 'max:500'],
            'category' => ['required', Rule::in(['general', 'disabled', 'quota'])],
            'status' => ['required', Rule::in(['active', 'alumni', 'transferred', 'inactive'])],
            'admission_date' => ['nullable', 'date'],
            'previous_school' => ['nullable', 'string', 'max:200'],
            'roll_no' => ['nullable', 'string', 'max:50'],
            'class_id' => [
                'required',
                'integer',
                Rule::exists('classes', 'id')
                    ->where('school_id', $schoolId)
                    ->whereNull('deleted_at'),
            ],
            'section_id' => ['nullable', 'integer', $sectionRule],
            'guardian' => [
                'required',
                'array:name,relation,phone,email,occupation,address',
            ],
            'guardian.name' => ['required', 'string', 'max:150'],
            'guardian.relation' => ['required', 'string', 'max:50'],
            'guardian.phone' => ['nullable', 'string', 'max:20'],
            'guardian.email' => ['nullable', 'email', 'max:150'],
            'guardian.occupation' => ['nullable', 'string', 'max:100'],
            'guardian.address' => ['nullable', 'string', 'max:500'],
        ];
    }

    private function teacherCanAccessPlacement(
        User $user,
        int $schoolId,
        int $classId,
        ?int $sectionId,
    ): bool {
        if (! $user->hasRole('teacher')) {
            return true;
        }

        $staffId = Staff::query()
            ->where('school_id', $schoolId)
            ->where('user_id', $user->id)
            ->value('id');
        if (! $staffId) {
            return false;
        }

        return Timetable::query()
            ->where('school_id', $schoolId)
            ->where('teacher_id', $staffId)
            ->where('class_id', $classId)
            ->where(function (Builder $builder) use ($sectionId): void {
                $builder->whereNull('section_id');
                if ($sectionId !== null) {
                    $builder->orWhere('section_id', $sectionId);
                }
            })
            ->exists();
    }
}
