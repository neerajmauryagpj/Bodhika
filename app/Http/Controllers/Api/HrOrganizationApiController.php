<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Department;
use App\Models\Designation;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Validation\Rule;

class HrOrganizationApiController extends Controller
{
    public function departments(Request $request): JsonResponse
    {
        $user = $this->authorizePermission($request, 'staff.view');
        $schoolId = $this->schoolId($request);
        $filters = $request->validate([
            'search' => ['sometimes', 'nullable', 'string', 'max:100'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);
        $search = trim($filters['search'] ?? '');
        $query = $this->departmentQuery($schoolId)
            ->withCount([
                'staff as staff_count' => fn (Builder $builder) => $builder->where('school_id', $schoolId),
                'designations as designations_count' => fn (Builder $builder) => $builder->where('school_id', $schoolId),
            ])
            ->when($search !== '', fn (Builder $builder) => $builder
                ->where(fn (Builder $searchQuery) => $searchQuery
                    ->where('name', 'like', '%'.$search.'%')
                    ->orWhere('code', 'like', '%'.$search.'%')))
            ->orderBy('name');

        return $this->paginatedResponse(
            $query->paginate($filters['per_page'] ?? 50)->appends($filters),
            fn (Department $department): array => $this->presentDepartment($department),
            $this->capabilities($user),
            'Departments loaded.',
        );
    }

    public function showDepartment(Request $request, int $departmentId): JsonResponse
    {
        $user = $this->authorizePermission($request, 'staff.view');
        $schoolId = $this->schoolId($request);
        $department = $this->departmentQuery($schoolId)
            ->withCount([
                'staff as staff_count' => fn (Builder $builder) => $builder->where('school_id', $schoolId),
                'designations as designations_count' => fn (Builder $builder) => $builder->where('school_id', $schoolId),
            ])
            ->findOrFail($departmentId);

        return response()->json([
            'data' => [
                ...$this->presentDepartment($department),
                'capabilities' => $this->capabilities($user),
            ],
            'message' => 'Department loaded.',
        ]);
    }

    public function storeDepartment(Request $request): JsonResponse
    {
        $this->authorizePermission($request, 'staff.create');
        $schoolId = $this->schoolId($request);
        $data = $request->validate($this->departmentRules());
        $department = Department::create($data + ['school_id' => $schoolId]);
        $department = $this->departmentQuery($schoolId)
            ->withCount([
                'staff as staff_count' => fn (Builder $builder) => $builder->where('school_id', $schoolId),
                'designations as designations_count' => fn (Builder $builder) => $builder->where('school_id', $schoolId),
            ])
            ->findOrFail($department->id);

        return response()->json([
            'data' => $this->presentDepartment($department),
            'message' => 'Department created.',
        ], 201);
    }

    public function updateDepartment(Request $request, int $departmentId): JsonResponse
    {
        $this->authorizePermission($request, 'staff.edit');
        $schoolId = $this->schoolId($request);
        $department = $this->departmentQuery($schoolId)->findOrFail($departmentId);
        $data = $request->validate($this->departmentRules());
        $department->update($data);
        $department = $this->departmentQuery($schoolId)
            ->withCount([
                'staff as staff_count' => fn (Builder $builder) => $builder->where('school_id', $schoolId),
                'designations as designations_count' => fn (Builder $builder) => $builder->where('school_id', $schoolId),
            ])
            ->findOrFail($department->id);

        return response()->json([
            'data' => $this->presentDepartment($department),
            'message' => 'Department updated.',
        ]);
    }

    public function destroyDepartment(Request $request, int $departmentId): JsonResponse
    {
        $this->authorizePermission($request, 'staff.delete');
        $schoolId = $this->schoolId($request);
        $department = $this->departmentQuery($schoolId)
            ->withCount([
                'staff as staff_count' => fn (Builder $builder) => $builder->where('school_id', $schoolId),
                'designations as designations_count' => fn (Builder $builder) => $builder->where('school_id', $schoolId),
            ])
            ->findOrFail($departmentId);

        if ($department->staff_count > 0 || $department->designations_count > 0) {
            return response()->json([
                'message' => 'This department cannot be deleted while staff or designations are assigned to it.',
            ], 409);
        }

        $department->delete();

        return response()->json([
            'data' => ['id' => $department->id],
            'message' => 'Department deleted.',
        ]);
    }

    public function designations(Request $request): JsonResponse
    {
        $user = $this->authorizePermission($request, 'staff.view');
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
        $search = trim($filters['search'] ?? '');
        $query = $this->designationQuery($schoolId)
            ->with('department:id,name')
            ->withCount([
                'staff as staff_count' => fn (Builder $builder) => $builder->where('school_id', $schoolId),
            ])
            ->when(
                $filters['department_id'] ?? null,
                fn (Builder $builder, int $departmentId) => $builder->where('department_id', $departmentId),
            )
            ->when($search !== '', fn (Builder $builder) => $builder
                ->where('name', 'like', '%'.$search.'%'))
            ->orderBy('name');

        return $this->paginatedResponse(
            $query->paginate($filters['per_page'] ?? 50)->appends($filters),
            fn (Designation $designation): array => $this->presentDesignation($designation),
            $this->capabilities($user),
            'Designations loaded.',
        );
    }

    public function showDesignation(Request $request, int $designationId): JsonResponse
    {
        $user = $this->authorizePermission($request, 'staff.view');
        $schoolId = $this->schoolId($request);
        $designation = $this->designationQuery($schoolId)
            ->with('department:id,name')
            ->withCount([
                'staff as staff_count' => fn (Builder $builder) => $builder->where('school_id', $schoolId),
            ])
            ->findOrFail($designationId);

        return response()->json([
            'data' => [
                ...$this->presentDesignation($designation),
                'capabilities' => $this->capabilities($user),
            ],
            'message' => 'Designation loaded.',
        ]);
    }

    public function storeDesignation(Request $request): JsonResponse
    {
        $this->authorizePermission($request, 'staff.create');
        $schoolId = $this->schoolId($request);
        $data = $request->validate($this->designationRules($schoolId));
        $designation = Designation::create($data + ['school_id' => $schoolId]);
        $designation = $this->designationQuery($schoolId)
            ->with('department:id,name')
            ->withCount([
                'staff as staff_count' => fn (Builder $builder) => $builder->where('school_id', $schoolId),
            ])
            ->findOrFail($designation->id);

        return response()->json([
            'data' => $this->presentDesignation($designation),
            'message' => 'Designation created.',
        ], 201);
    }

    public function updateDesignation(Request $request, int $designationId): JsonResponse
    {
        $this->authorizePermission($request, 'staff.edit');
        $schoolId = $this->schoolId($request);
        $designation = $this->designationQuery($schoolId)->findOrFail($designationId);
        $data = $request->validate($this->designationRules($schoolId));

        if (
            (int) ($designation->department_id ?? 0) !== (int) ($data['department_id'] ?? 0)
            && $designation->staff()->where('school_id', $schoolId)->exists()
        ) {
            return response()->json([
                'message' => 'The department cannot be changed while staff members are assigned to this designation.',
            ], 409);
        }

        $designation->update($data);
        $designation = $this->designationQuery($schoolId)
            ->with('department:id,name')
            ->withCount([
                'staff as staff_count' => fn (Builder $builder) => $builder->where('school_id', $schoolId),
            ])
            ->findOrFail($designation->id);

        return response()->json([
            'data' => $this->presentDesignation($designation),
            'message' => 'Designation updated.',
        ]);
    }

    public function destroyDesignation(Request $request, int $designationId): JsonResponse
    {
        $this->authorizePermission($request, 'staff.delete');
        $schoolId = $this->schoolId($request);
        $designation = $this->designationQuery($schoolId)
            ->withCount([
                'staff as staff_count' => fn (Builder $builder) => $builder->where('school_id', $schoolId),
            ])
            ->findOrFail($designationId);

        if ($designation->staff_count > 0) {
            return response()->json([
                'message' => 'This designation cannot be deleted while staff members are assigned to it.',
            ], 409);
        }

        $designation->delete();

        return response()->json([
            'data' => ['id' => $designation->id],
            'message' => 'Designation deleted.',
        ]);
    }

    private function departmentQuery(int $schoolId): Builder
    {
        return Department::query()->where('school_id', $schoolId);
    }

    private function designationQuery(int $schoolId): Builder
    {
        return Designation::query()->where('school_id', $schoolId);
    }

    private function departmentRules(): array
    {
        return [
            'name' => ['required', 'string', 'max:100'],
            'code' => ['nullable', 'string', 'max:20'],
            'description' => ['nullable', 'string', 'max:500'],
        ];
    }

    private function designationRules(int $schoolId): array
    {
        return [
            'department_id' => [
                'nullable',
                'integer',
                Rule::exists('departments', 'id')
                    ->where('school_id', $schoolId)
                    ->whereNull('deleted_at'),
            ],
            'name' => ['required', 'string', 'max:100'],
            'description' => ['nullable', 'string', 'max:500'],
        ];
    }

    private function presentDepartment(Department $department): array
    {
        return [
            'id' => $department->id,
            'name' => $department->name,
            'code' => $department->code,
            'description' => $department->description,
            'staff_count' => (int) ($department->staff_count ?? 0),
            'designations_count' => (int) ($department->designations_count ?? 0),
        ];
    }

    private function presentDesignation(Designation $designation): array
    {
        return [
            'id' => $designation->id,
            'name' => $designation->name,
            'description' => $designation->description,
            'department_id' => $designation->department_id,
            'department' => $designation->department
                ? ['id' => $designation->department->id, 'name' => $designation->department->name]
                : null,
            'staff_count' => (int) ($designation->staff_count ?? 0),
        ];
    }

    private function capabilities(User $user): array
    {
        return [
            'can_create' => $user->can('staff.create'),
            'can_edit' => $user->can('staff.edit'),
            'can_delete' => $user->can('staff.delete'),
        ];
    }

    private function paginatedResponse(
        LengthAwarePaginator $paginator,
        callable $present,
        array $capabilities,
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
            'capabilities' => $capabilities,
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
}
