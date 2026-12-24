<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Department;
use App\Models\Designation;
use App\Models\Staff;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Validation\Rule;

class StaffDirectoryController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless($user && $user->can('staff.view'), 403);
        $schoolId = $this->schoolId($request);
        $designationRule = Rule::exists('designations', 'id')->where('school_id', $schoolId);
        if ($request->filled('department_id')) {
            $designationRule->where('department_id', $request->integer('department_id'));
        }

        $filters = $request->validate([
            'search' => ['sometimes', 'nullable', 'string', 'max:100'],
            'department_id' => [
                'sometimes',
                'nullable',
                'integer',
                Rule::exists('departments', 'id')->where('school_id', $schoolId),
            ],
            'designation_id' => [
                'sometimes',
                'nullable',
                'integer',
                $designationRule,
            ],
            'status' => ['sometimes', 'nullable', Rule::in(['active', 'resigned', 'terminated', 'on_leave'])],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $query = Staff::query()
            ->where('school_id', $schoolId)
            ->select([
                'staff.id',
                'staff.school_id',
                'staff.department_id',
                'staff.designation_id',
                'staff.emp_id',
                'staff.first_name',
                'staff.last_name',
                'staff.status',
                'staff.photo',
            ])
            ->with([
                'department:id,name',
                'designation:id,name',
            ]);

        $search = trim($filters['search'] ?? '');
        if ($search !== '') {
            $query->where(function (Builder $builder) use ($search): void {
                $builder->where('first_name', 'like', '%' . $search . '%')
                    ->orWhere('last_name', 'like', '%' . $search . '%')
                    ->orWhere('emp_id', 'like', '%' . $search . '%')
                    ->orWhere('email', 'like', '%' . $search . '%');
            });
        }

        $query->when($filters['department_id'] ?? null, fn (Builder $builder, int $departmentId) => $builder->where('department_id', $departmentId))
            ->when($filters['designation_id'] ?? null, fn (Builder $builder, int $designationId) => $builder->where('designation_id', $designationId))
            ->when($filters['status'] ?? null, fn (Builder $builder, string $status) => $builder->where('status', $status))
            ->latest();

        $perPage = $request->integer('per_page', 20);
        $paginator = $query->paginate($perPage)->appends($filters);

        return $this->paginatedResponse(
            $paginator,
            fn (Staff $staff): array => $this->staffSummary($staff),
            'Staff loaded.',
        );
    }

    public function show(Request $request, int $staffId): JsonResponse
    {
        $user = $request->user();
        abort_unless($user && $user->can('staff.view'), 403);
        $staff = $this->staffDetailQuery($this->schoolId($request), $user)
            ->findOrFail($staffId);

        return response()->json([
            'data' => $this->staffDetail($staff, $user),
            'message' => 'Staff member loaded.',
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $user = $this->authorizePermission($request, 'staff.create');
        $schoolId = $this->schoolId($request);
        $data = $request->validate($this->inputRules($request, $schoolId, $user));
        $staff = Staff::create([
            ...$data,
            'school_id' => $schoolId,
        ]);
        $staff = $this->staffDetailQuery($schoolId, $user)->findOrFail($staff->id);

        return response()->json([
            'data' => $this->staffDetail($staff, $user),
            'message' => 'Staff member created.',
        ], 201);
    }

    public function update(Request $request, int $staffId): JsonResponse
    {
        $user = $this->authorizePermission($request, 'staff.edit');
        $schoolId = $this->schoolId($request);
        $staff = $this->staffDetailQuery($schoolId, $user)->findOrFail($staffId);
        $data = $request->validate($this->inputRules($request, $schoolId, $user));
        $staff->update($data);
        $staff = $this->staffDetailQuery($schoolId, $user)->findOrFail($staffId);

        return response()->json([
            'data' => $this->staffDetail($staff, $user),
            'message' => 'Staff member updated.',
        ]);
    }

    public function destroy(Request $request, int $staffId): JsonResponse
    {
        $user = $this->authorizePermission($request, 'staff.delete');
        $staff = $this->staffDetailQuery($this->schoolId($request), $user)
            ->findOrFail($staffId);
        $staff->delete();

        return response()->json([
            'data' => null,
            'message' => 'Staff member removed.',
        ]);
    }

    public function departments(Request $request): JsonResponse
    {
        $this->authorizePermission($request, 'staff.view');
        $filters = $request->validate([
            'search' => ['sometimes', 'nullable', 'string', 'max:100'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);
        $query = Department::query()
            ->where('school_id', $this->schoolId($request))
            ->select(['id', 'school_id', 'name'])
            ->when(
                trim($filters['search'] ?? '') !== '',
                fn (Builder $builder) => $builder->where(
                    'name',
                    'like',
                    '%' . trim($filters['search']) . '%',
                ),
            )
            ->orderBy('name');

        return $this->paginatedResponse(
            $query->paginate($request->integer('per_page', 50))->appends($filters),
            fn (Department $department): array => [
                'id' => $department->id,
                'name' => $department->name,
            ],
            'Departments loaded.',
        );
    }

    public function designations(Request $request): JsonResponse
    {
        $this->authorizePermission($request, 'staff.view');
        $schoolId = $this->schoolId($request);
        $filters = $request->validate([
            'search' => ['sometimes', 'nullable', 'string', 'max:100'],
            'department_id' => [
                'sometimes',
                'nullable',
                'integer',
                Rule::exists('departments', 'id')
                    ->where('school_id', $schoolId)
                    ->whereNull('deleted_at'),
            ],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);
        $query = Designation::query()
            ->where('school_id', $schoolId)
            ->select(['id', 'school_id', 'department_id', 'name'])
            ->with('department:id,name')
            ->when(
                $filters['department_id'] ?? null,
                fn (Builder $builder, int $departmentId) => $builder->where('department_id', $departmentId),
            )
            ->when(
                trim($filters['search'] ?? '') !== '',
                fn (Builder $builder) => $builder->where(
                    'name',
                    'like',
                    '%' . trim($filters['search']) . '%',
                ),
            )
            ->orderBy('name');

        return $this->paginatedResponse(
            $query->paginate($request->integer('per_page', 50))->appends($filters),
            fn (Designation $designation): array => [
                'id' => $designation->id,
                'name' => $designation->name,
                'department_id' => $designation->department_id,
                'department' => $designation->department
                    ? ['id' => $designation->department->id, 'name' => $designation->department->name]
                    : null,
            ],
            'Designations loaded.',
        );
    }

    private function staffDetailQuery(int $schoolId, User $user): Builder
    {
        $fields = [
            'id',
            'school_id',
            'department_id',
            'designation_id',
            'emp_id',
            'first_name',
            'last_name',
            'status',
            'photo',
        ];
        if ($user->can('staff.edit')) {
            $fields = [
                ...$fields,
                'gender',
                'date_of_birth',
                'blood_group',
                'religion',
                'nationality',
                'phone',
                'email',
                'address',
                'joining_date',
                'notes',
            ];
        }
        if ($user->can('payroll.view')) {
            $fields = [...$fields, 'salary_type', 'salary'];
        }

        return Staff::query()
            ->where('school_id', $schoolId)
            ->select($fields)
            ->with([
                'department:id,name',
                'designation:id,name',
            ]);
    }

    private function staffSummary(Staff $staff): array
    {
        return [
            'id' => $staff->id,
            'full_name' => $staff->full_name,
            'emp_id' => $staff->emp_id,
            'status' => $staff->status,
            'photo_url' => $staff->photo_url,
            'department' => $staff->department
                ? ['id' => $staff->department->id, 'name' => $staff->department->name]
                : null,
            'designation' => $staff->designation
                ? ['id' => $staff->designation->id, 'name' => $staff->designation->name]
                : null,
        ];
    }

    private function staffDetail(Staff $staff, User $user): array
    {
        $data = $this->staffSummary($staff);

        if ($user->can('staff.edit')) {
            $data += [
                'first_name' => $staff->first_name,
                'last_name' => $staff->last_name,
                'gender' => $staff->gender,
                'date_of_birth' => $staff->date_of_birth?->toDateString(),
                'blood_group' => $staff->blood_group,
                'religion' => $staff->religion,
                'nationality' => $staff->nationality,
                'phone' => $staff->phone,
                'email' => $staff->email,
                'address' => $staff->address,
                'joining_date' => $staff->joining_date?->toDateString(),
                'notes' => $staff->notes,
            ];
        }

        if ($user->can('payroll.view')) {
            $data += [
                'salary_type' => $staff->salary_type,
                'salary' => $staff->salary,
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

    private function inputRules(Request $request, int $schoolId, User $user): array
    {
        $designationRule = Rule::exists('designations', 'id')
            ->where('school_id', $schoolId)
            ->whereNull('deleted_at');
        if ($request->filled('department_id')) {
            $designationRule->where('department_id', $request->input('department_id'));
        }

        $rules = [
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
            'department_id' => [
                'nullable',
                'integer',
                Rule::exists('departments', 'id')
                    ->where('school_id', $schoolId)
                    ->whereNull('deleted_at'),
            ],
            'designation_id' => ['nullable', 'integer', $designationRule],
            'joining_date' => ['nullable', 'date'],
            'status' => ['required', Rule::in(['active', 'resigned', 'terminated', 'on_leave'])],
            'notes' => ['nullable', 'string', 'max:1000'],
        ];

        if ($user->can('payroll.view')) {
            $rules['salary_type'] = ['required', Rule::in(['fixed', 'hourly'])];
            $rules['salary'] = ['nullable', 'numeric', 'min:0'];
        } else {
            $rules['salary_type'] = ['prohibited'];
            $rules['salary'] = ['prohibited'];
        }

        return $rules;
    }
}
