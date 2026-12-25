<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Controllers\SchoolAdmin\Concerns\AuthorizesSchoolSetup;
use App\Models\Announcement;
use App\Models\Exam;
use App\Models\FeeStructure;
use App\Models\Holiday;
use App\Models\Homework;
use App\Models\LessonPlan;
use App\Models\Mark;
use App\Models\OnlineClass;
use App\Models\SchoolClass;
use App\Models\Section;
use App\Models\Shift;
use App\Models\Student;
use App\Models\Subject;
use App\Models\Syllabus;
use App\Models\Timetable;
use App\Services\SchoolSetupDeletionGuard;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class SchoolSetupController extends Controller
{
    use AuthorizesSchoolSetup {
        authorizeSchoolSetup as protected authorizeSchoolSetupWithPermissions;
    }

    private const MODELS = [
        'classes' => SchoolClass::class,
        'sections' => Section::class,
        'subjects' => Subject::class,
        'shifts' => Shift::class,
        'holidays' => Holiday::class,
    ];

    public function index(Request $request, string $resource): JsonResponse
    {
        $this->authorizeApiSchoolSetup('view');
        $schoolId = $this->schoolId($request);
        $filters = $request->validate($this->filterRules($resource, $schoolId));
        $query = $this->query($resource, $schoolId);

        if (in_array($resource, ['sections', 'subjects'], true) && isset($filters['class_id'])) {
            $query->where('class_id', $filters['class_id']);
        }

        if ($resource === 'holidays') {
            $query->when($filters['date_from'] ?? null, fn (Builder $builder, string $date) => $builder->whereDate('date', '>=', $date))
                ->when($filters['date_to'] ?? null, fn (Builder $builder, string $date) => $builder->whereDate('date', '<=', $date));
        }

        $search = trim($filters['search'] ?? '');
        if ($search !== '') {
            $query->where(function (Builder $builder) use ($resource, $search): void {
                if ($resource === 'subjects') {
                    $builder->where('name', 'like', '%' . $search . '%')
                        ->orWhere('code', 'like', '%' . $search . '%');
                } elseif ($resource === 'holidays') {
                    $builder->where('name', 'like', '%' . $search . '%')
                        ->orWhere('description', 'like', '%' . $search . '%');
                    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $search)) {
                        $builder->orWhereDate('date', $search);
                    }
                } else {
                    $builder->where('name', 'like', '%' . $search . '%');
                }
            });
        }

        $this->applyRelations($query, $resource, $schoolId);
        $this->applyOrdering($query, $resource);

        $perPage = min(max($request->integer('per_page', 15), 1), 100);
        $paginator = $query->paginate($perPage)->appends([
            ...$filters,
            'per_page' => $perPage,
        ]);

        return response()->json([
            'data' => $paginator->getCollection()
                ->map(fn (Model $record) => $this->present($resource, $record))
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
            'message' => 'School setup records loaded.',
        ]);
    }

    public function show(Request $request, string $resource, int $id): JsonResponse
    {
        $this->authorizeApiSchoolSetup('view');
        $schoolId = $this->schoolId($request);
        $query = $this->query($resource, $schoolId);
        $this->applyRelations($query, $resource, $schoolId);
        $record = $query->findOrFail($id);

        return response()->json([
            'data' => $this->present($resource, $record),
            'message' => 'School setup record loaded.',
        ]);
    }

    public function store(Request $request, string $resource): JsonResponse
    {
        $this->authorizeApiSchoolSetup('create');
        $schoolId = $this->schoolId($request);
        $data = $request->validate($this->inputRules($request, $resource, $schoolId));
        $model = self::MODELS[$resource];
        $record = $model::create($data);

        $query = $this->query($resource, $schoolId);
        $this->applyRelations($query, $resource, $schoolId);
        $record = $query->findOrFail($record->getKey());

        return response()->json([
            'data' => $this->present($resource, $record),
            'message' => 'School setup record created.',
        ], 201);
    }

    public function update(
        Request $request,
        string $resource,
        int $id,
        SchoolSetupDeletionGuard $deletionGuard
    ): JsonResponse
    {
        $this->authorizeApiSchoolSetup('edit');
        $schoolId = $this->schoolId($request);
        $record = $this->query($resource, $schoolId)->findOrFail($id);
        $data = $request->validate($this->inputRules($request, $resource, $schoolId, $id));

        if (
            in_array($resource, ['sections', 'subjects'], true)
            && (int) $record->class_id !== (int) $data['class_id']
            && $deletionGuard->hasDependents($resource, $record)
        ) {
            return response()->json([
                'message' => 'This record cannot be moved while other school records depend on it.',
            ], 409);
        }

        $record->update($data);

        $query = $this->query($resource, $schoolId);
        $this->applyRelations($query, $resource, $schoolId);
        $record = $query->findOrFail($record->getKey());

        return response()->json([
            'data' => $this->present($resource, $record),
            'message' => 'School setup record updated.',
        ]);
    }

    public function destroy(
        Request $request,
        string $resource,
        int $id,
        SchoolSetupDeletionGuard $deletionGuard
    ): JsonResponse {
        $this->authorizeApiSchoolSetup('delete');
        $record = $this->query($resource, $this->schoolId($request))->findOrFail($id);

        if ($deletionGuard->hasDependents($resource, $record)) {
            return response()->json([
                'message' => 'This record cannot be deleted while other school records depend on it.',
            ], 409);
        }

        $record->delete();

        return response()->json([
            'data' => null,
            'message' => 'School setup record deleted.',
        ]);
    }

    private function query(string $resource, int $schoolId): Builder
    {
        $model = self::MODELS[$resource];

        return $model::query()->where('school_id', $schoolId);
    }

    private function schoolId(Request $request): int
    {
        $schoolId = $request->user()?->school_id;
        abort_unless($schoolId, 403, 'A school context is required for this account.');

        return (int) $schoolId;
    }

    private function authorizeApiSchoolSetup(string $action): void
    {
        abort_unless(! request()->user()?->hasRole('super-admin'), 403);

        $this->authorizeSchoolSetupWithPermissions($action);
    }

    private function filterRules(string $resource, int $schoolId): array
    {
        $rules = [
            'search' => ['sometimes', 'nullable', 'string', 'max:100'],
        ];

        if (in_array($resource, ['sections', 'subjects'], true)) {
            $rules['class_id'] = [
                'sometimes',
                'nullable',
                'integer',
                Rule::exists('classes', 'id')
                    ->where('school_id', $schoolId)
                    ->whereNull('deleted_at'),
            ];
        }

        if ($resource === 'holidays') {
            $rules['date_from'] = ['sometimes', 'nullable', 'date'];
            $rules['date_to'] = ['sometimes', 'nullable', 'date'];
        }

        return $rules;
    }

    private function inputRules(Request $request, string $resource, int $schoolId, ?int $id = null): array
    {
        return match ($resource) {
            'classes' => [
                'name' => [
                    'required',
                    'string',
                    'max:100',
                    Rule::unique('classes', 'name')
                        ->whereNull('deleted_at')
                        ->where('school_id', $schoolId)
                        ->ignore($id),
                ],
                'numeric_name' => ['nullable', 'integer', 'min:1'],
                'capacity' => ['nullable', 'integer', 'min:0'],
            ],
            'sections' => [
                'class_id' => [
                    'required',
                    'integer',
                    Rule::exists('classes', 'id')
                        ->where('school_id', $schoolId)
                        ->whereNull('deleted_at'),
                ],
                'name' => [
                    'required',
                    'string',
                    'max:100',
                    Rule::unique('sections', 'name')
                        ->whereNull('deleted_at')
                        ->where('school_id', $schoolId)
                        ->where('class_id', $request->input('class_id'))
                        ->ignore($id),
                ],
                'capacity' => ['nullable', 'integer', 'min:0'],
            ],
            'subjects' => [
                'class_id' => [
                    'required',
                    'integer',
                    Rule::exists('classes', 'id')
                        ->where('school_id', $schoolId)
                        ->whereNull('deleted_at'),
                ],
                'name' => [
                    'required',
                    'string',
                    'max:150',
                    Rule::unique('subjects', 'name')
                        ->whereNull('deleted_at')
                        ->where('school_id', $schoolId)
                        ->where('class_id', $request->input('class_id'))
                        ->ignore($id),
                ],
                'code' => [
                    'nullable',
                    'string',
                    'max:20',
                    Rule::unique('subjects', 'code')
                        ->whereNull('deleted_at')
                        ->where('school_id', $schoolId)
                        ->where('class_id', $request->input('class_id'))
                        ->ignore($id),
                ],
                'type' => ['required', Rule::in(['theory', 'practical'])],
                'full_marks' => ['nullable', 'integer', 'min:1'],
                'pass_marks' => ['nullable', 'integer', 'min:1'],
            ],
            'shifts' => [
                'name' => [
                    'required',
                    'string',
                    'max:100',
                    Rule::unique('shifts', 'name')
                        ->whereNull('deleted_at')
                        ->where('school_id', $schoolId)
                        ->ignore($id),
                ],
                'start_time' => ['required', 'date_format:H:i'],
                'end_time' => ['required', 'date_format:H:i', 'after_or_equal:start_time'],
            ],
            'holidays' => [
                'name' => ['required', 'string', 'max:150'],
                'date' => [
                    'required',
                    'date',
                    Rule::unique('holidays', 'date')->where('school_id', $schoolId)->ignore($id),
                    function (string $attribute, mixed $value, \Closure $fail) use ($schoolId, $id): void {
                        $duplicate = Holiday::withoutGlobalScopes()
                            ->where('school_id', $schoolId)
                            ->whereDate('date', $value)
                            ->when($id !== null, fn (Builder $builder) => $builder->where('id', '!=', $id))
                            ->exists();

                        if ($duplicate) {
                            $fail('A holiday already exists for this date.');
                        }
                    },
                ],
                'description' => ['nullable', 'string', 'max:300'],
            ],
        };
    }

    private function applyRelations(Builder $query, string $resource, int $schoolId): void
    {
        if ($resource === 'classes') {
            $query->withCount([
                'sections' => fn (Builder $builder) => $builder->where('school_id', $schoolId),
                'subjects' => fn (Builder $builder) => $builder->where('school_id', $schoolId),
            ]);
        } elseif (in_array($resource, ['sections', 'subjects'], true)) {
            $query->with([
                'schoolClass' => fn (BelongsTo $builder) => $builder
                    ->where('school_id', $schoolId)
                    ->select('id', 'name'),
            ]);
        }
    }

    private function applyOrdering(Builder $query, string $resource): void
    {
        match ($resource) {
            'classes' => $query->orderBy('numeric_name')->orderBy('name'),
            'sections', 'subjects' => $query->orderBy('class_id')->orderBy('name'),
            'shifts' => $query->orderBy('start_time'),
            'holidays' => $query->orderBy('date'),
        };
    }

    private function present(string $resource, Model $record): array
    {
        return match ($resource) {
            'classes' => [
                'id' => $record->id,
                'name' => $record->name,
                'numeric_name' => $record->numeric_name,
                'capacity' => $record->capacity,
                'class_teacher_id' => $record->class_teacher_id,
                'sections_count' => $record->sections_count,
                'subjects_count' => $record->subjects_count,
            ],
            'sections' => [
                'id' => $record->id,
                'class_id' => $record->class_id,
                'name' => $record->name,
                'capacity' => $record->capacity,
                'school_class' => $record->schoolClass ? [
                    'id' => $record->schoolClass->id,
                    'name' => $record->schoolClass->name,
                ] : null,
            ],
            'subjects' => [
                'id' => $record->id,
                'class_id' => $record->class_id,
                'name' => $record->name,
                'code' => $record->code,
                'type' => $record->type,
                'full_marks' => $record->full_marks,
                'pass_marks' => $record->pass_marks,
                'school_class' => $record->schoolClass ? [
                    'id' => $record->schoolClass->id,
                    'name' => $record->schoolClass->name,
                ] : null,
            ],
            'shifts' => [
                'id' => $record->id,
                'name' => $record->name,
                'start_time' => substr((string) $record->start_time, 0, 5),
                'end_time' => substr((string) $record->end_time, 0, 5),
            ],
            'holidays' => [
                'id' => $record->id,
                'name' => $record->name,
                'date' => $record->date?->toDateString(),
                'description' => $record->description,
            ],
        };
    }
}
