<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Attendance;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\Payroll;
use App\Models\SalaryStructure;
use App\Models\Staff;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class HrOperationsApiController extends Controller
{
    public function leaveTypes(Request $request): JsonResponse
    {
        $user = $this->authorizePermission($request, 'leave.view');
        $schoolId = $this->schoolId($request);
        if ($request->query->has('active')) {
            $request->merge([
                'active' => filter_var(
                    $request->query('active'),
                    FILTER_VALIDATE_BOOLEAN,
                ),
            ]);
        }
        $filters = $request->validate([
            'search' => ['sometimes', 'nullable', 'string', 'max:100'],
            'active' => ['sometimes', 'nullable', 'boolean'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $query = LeaveType::query()
            ->where('school_id', $schoolId)
            ->withCount('leaveRequests')
            ->when(trim($filters['search'] ?? '') !== '', fn (Builder $builder) => $builder
                ->where('name', 'like', '%'.trim($filters['search']).'%'))
            ->when(array_key_exists('active', $filters), fn (Builder $builder) => $builder
                ->where('is_active', filter_var($filters['active'], FILTER_VALIDATE_BOOLEAN)))
            ->orderBy('name');

        $paginator = $query->paginate($filters['per_page'] ?? 20)->appends($filters);

        return $this->paginated(
            $paginator,
            fn (LeaveType $type): array => [
                'id' => $type->id,
                'name' => $type->name,
                'max_days_per_year' => $type->max_days_per_year,
                'is_paid' => $type->is_paid,
                'description' => $type->description,
                'is_active' => $type->is_active,
                'leave_requests_count' => (int) $type->leave_requests_count,
            ],
            $this->leaveCapabilities($user),
        );
    }

    public function storeLeaveType(Request $request): JsonResponse
    {
        $this->authorizePermission($request, 'leave.approve');
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'max_days_per_year' => ['required', 'integer', 'min:0', 'max:365'],
            'is_paid' => ['sometimes', 'boolean'],
            'description' => ['nullable', 'string', 'max:255'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        $type = LeaveType::create($data + [
            'school_id' => $this->schoolId($request),
            'is_paid' => $data['is_paid'] ?? true,
            'is_active' => $data['is_active'] ?? true,
        ]);

        return response()->json([
            'data' => $this->leaveTypeData($type),
            'message' => 'Leave type created.',
        ], 201);
    }

    public function updateLeaveType(Request $request, int $leaveTypeId): JsonResponse
    {
        $this->authorizePermission($request, 'leave.approve');
        $type = LeaveType::query()
            ->where('school_id', $this->schoolId($request))
            ->findOrFail($leaveTypeId);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'max_days_per_year' => ['required', 'integer', 'min:0', 'max:365'],
            'is_paid' => ['sometimes', 'boolean'],
            'description' => ['nullable', 'string', 'max:255'],
            'is_active' => ['sometimes', 'boolean'],
        ]);
        $type->update($data);

        return response()->json([
            'data' => $this->leaveTypeData($type->fresh()),
            'message' => 'Leave type updated.',
        ]);
    }

    public function destroyLeaveType(Request $request, int $leaveTypeId): JsonResponse
    {
        $this->authorizePermission($request, 'leave.approve');
        $type = LeaveType::query()
            ->where('school_id', $this->schoolId($request))
            ->withCount('leaveRequests')
            ->findOrFail($leaveTypeId);

        if ($type->leave_requests_count > 0) {
            return response()->json([
                'message' => 'This leave type cannot be deleted because leave requests use it.',
            ], 409);
        }

        $type->delete();

        return response()->json([
            'data' => ['id' => $type->id],
            'message' => 'Leave type deleted.',
        ]);
    }

    public function leaves(Request $request): JsonResponse
    {
        $user = $this->authorizePermission($request, 'leave.view');
        $schoolId = $this->schoolId($request);
        $filters = $request->validate([
            'status' => ['sometimes', 'nullable', Rule::in(['pending', 'approved', 'rejected'])],
            'staff_id' => ['sometimes', 'nullable', 'integer', Rule::exists('staff', 'id')->where('school_id', $schoolId)->whereNull('deleted_at')],
            'department_id' => ['sometimes', 'nullable', 'integer', Rule::exists('departments', 'id')->where('school_id', $schoolId)->whereNull('deleted_at')],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $query = LeaveRequest::query()
            ->where('school_id', $schoolId)
            ->with([
                'staff:id,first_name,last_name,emp_id,department_id',
                'staff.department:id,name',
                'leaveType:id,name,is_paid',
                'approvedBy:id,name',
            ])
            ->when($filters['status'] ?? null, fn (Builder $builder, string $status) => $builder->where('status', $status))
            ->when($filters['staff_id'] ?? null, fn (Builder $builder, int $staffId) => $builder->where('staff_id', $staffId))
            ->when($filters['department_id'] ?? null, fn (Builder $builder, int $departmentId) => $builder
                ->whereHas('staff', fn (Builder $staffQuery) => $staffQuery->where('department_id', $departmentId)))
            ->latest();

        if (! $user->can('leave.approve') && $user->can('leave.view')) {
            $ownStaff = $this->ownStaff($user);
            if ($ownStaff) {
                $query->where('staff_id', $ownStaff->id);
            } elseif (! $user->hasRole('school-admin')) {
                $query->whereRaw('1 = 0');
            }
        }

        $paginator = $query->paginate($filters['per_page'] ?? 20)->appends($filters);

        return $this->paginated(
            $paginator,
            fn (LeaveRequest $leave): array => $this->leaveData($leave),
            $this->leaveCapabilities($user),
        );
    }

    public function showLeave(Request $request, int $leaveId): JsonResponse
    {
        $user = $this->authorizePermission($request, 'leave.view');
        $leave = $this->leaveQuery($this->schoolId($request), $user)->findOrFail($leaveId);

        return response()->json([
            'data' => $this->leaveData($leave),
            'capabilities' => $this->leaveCapabilities($user),
            'message' => 'Leave request loaded.',
        ]);
    }

    public function storeLeave(Request $request): JsonResponse
    {
        $user = $this->authorizePermission($request, 'leave.apply');
        $schoolId = $this->schoolId($request);
        $ownStaff = $this->ownStaff($user);

        $rules = [
            'leave_type_id' => [
                'required',
                'integer',
                Rule::exists('leave_types', 'id')
                    ->where('school_id', $schoolId)
                    ->where('is_active', true)
                    ->whereNull('deleted_at'),
            ],
            'start_date' => ['required', 'date'],
            'end_date' => ['required', 'date', 'after_or_equal:start_date'],
            'reason' => ['nullable', 'string', 'max:500'],
        ];
        if ($user->can('leave.approve')) {
            $rules['staff_id'] = [
                'required',
                'integer',
                Rule::exists('staff', 'id')
                    ->where('school_id', $schoolId)
                    ->where('status', 'active')
                    ->whereNull('deleted_at'),
            ];
        }

        $data = $request->validate($rules);
        $staff = $user->can('leave.approve')
            ? Staff::query()->where('school_id', $schoolId)->findOrFail($data['staff_id'])
            : $ownStaff;

        abort_unless($staff && $staff->status === 'active', 403, 'An active staff record is required.');

        $start = Carbon::parse($data['start_date'])->startOfDay();
        $end = Carbon::parse($data['end_date'])->startOfDay();
        $days = $this->countWeekdays($start, $end);

        abort_if($days < 1, 422, 'Leave must include at least one weekday.');

        $overlap = LeaveRequest::query()
            ->where('school_id', $schoolId)
            ->where('staff_id', $staff->id)
            ->whereIn('status', ['pending', 'approved'])
            ->where('start_date', '<=', $end->toDateString())
            ->where('end_date', '>=', $start->toDateString())
            ->exists();
        abort_if($overlap, 422, 'This leave overlaps an existing pending or approved leave request.');

        $leaveType = LeaveType::query()
            ->where('school_id', $schoolId)
            ->findOrFail($data['leave_type_id']);

        if ($leaveType->max_days_per_year > 0) {
            $year = $start->year;
            $used = LeaveRequest::query()
                ->where('school_id', $schoolId)
                ->where('staff_id', $staff->id)
                ->where('leave_type_id', $leaveType->id)
                ->where('status', 'approved')
                ->whereYear('start_date', $year)
                ->sum('days');
            abort_if((int) $used + $days > $leaveType->max_days_per_year, 422,
                'This request exceeds the leave type annual balance.');
        }

        $leave = LeaveRequest::create([
            'school_id' => $schoolId,
            'staff_id' => $staff->id,
            'leave_type_id' => $leaveType->id,
            'start_date' => $start->toDateString(),
            'end_date' => $end->toDateString(),
            'days' => $days,
            'reason' => $data['reason'] ?? null,
            'status' => 'pending',
        ]);

        return response()->json([
            'data' => $this->leaveData($leave->load(['staff.department', 'leaveType', 'approvedBy'])),
            'message' => 'Leave request submitted.',
        ], 201);
    }

    public function approveLeave(Request $request, int $leaveId): JsonResponse
    {
        $this->authorizePermission($request, 'leave.approve');
        $leave = LeaveRequest::query()
            ->where('school_id', $this->schoolId($request))
            ->with(['staff.department', 'leaveType', 'approvedBy'])
            ->findOrFail($leaveId);
        $data = $request->validate([
            'action' => ['required', Rule::in(['approved', 'rejected'])],
            'approval_note' => ['nullable', 'string', 'max:500'],
        ]);

        if ($data['action'] === 'approved') {
            $leaveType = $leave->leaveType;
            if ($leaveType && $leaveType->max_days_per_year > 0) {
                $year = Carbon::parse($leave->start_date)->year;
                $used = LeaveRequest::query()
                    ->where('school_id', $leave->school_id)
                    ->where('staff_id', $leave->staff_id)
                    ->where('leave_type_id', $leave->leave_type_id)
                    ->where('status', 'approved')
                    ->whereYear('start_date', $year)
                    ->whereKeyNot($leave->id)
                    ->sum('days');
                abort_if((int) $used + $leave->days > $leaveType->max_days_per_year, 422,
                    'Approving this request would exceed the leave type annual balance.');
            }
        }

        $leave->update([
            'status' => $data['action'],
            'approved_by' => $request->user()->id,
            'approval_note' => $data['approval_note'] ?? null,
            'actioned_at' => now(),
        ]);

        return response()->json([
            'data' => $this->leaveData($leave->fresh()->load(['staff.department', 'leaveType', 'approvedBy'])),
            'message' => 'Leave request '.$data['action'].'.',
        ]);
    }

    public function cancelLeave(Request $request, int $leaveId): JsonResponse
    {
        $user = $this->authorizePermission($request, 'leave.apply');
        $leave = LeaveRequest::query()
            ->where('school_id', $this->schoolId($request))
            ->findOrFail($leaveId);
        $ownStaff = $this->ownStaff($user);

        abort_unless(
            $leave->status === 'pending'
                && (($ownStaff && $leave->staff_id === $ownStaff->id) || $user->can('leave.approve')),
            403,
            'Only a pending leave request owned by your staff record can be cancelled.',
        );

        $leave->delete();

        return response()->json([
            'data' => ['id' => $leave->id],
            'message' => 'Leave request cancelled.',
        ]);
    }

    public function salaryStructures(Request $request): JsonResponse
    {
        $this->authorizePermission($request, 'payroll.view');
        $schoolId = $this->schoolId($request);
        $filters = $request->validate([
            'department_id' => ['sometimes', 'nullable', 'integer', Rule::exists('departments', 'id')->where('school_id', $schoolId)->whereNull('deleted_at')],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);
        $query = Staff::query()
            ->where('school_id', $schoolId)
            ->where('status', 'active')
            ->with(['department:id,name', 'designation:id,name', 'salaryStructure'])
            ->when($filters['department_id'] ?? null, fn (Builder $builder, int $departmentId) => $builder
                ->where('department_id', $departmentId))
            ->orderBy('first_name');

        $paginator = $query->paginate($filters['per_page'] ?? 20)->appends($filters);

        return $this->paginated(
            $paginator,
            fn (Staff $staff): array => [
                'id' => $staff->id,
                'first_name' => $staff->first_name,
                'last_name' => $staff->last_name,
                'emp_id' => $staff->emp_id,
                'department' => $staff->department ? ['id' => $staff->department->id, 'name' => $staff->department->name] : null,
                'designation' => $staff->designation ? ['id' => $staff->designation->id, 'name' => $staff->designation->name] : null,
                'salary_structure' => $this->salaryStructureData($staff->salaryStructure),
            ],
            [
                'can_view' => true,
                'can_edit' => $request->user()->can('payroll.generate'),
                'can_generate' => $request->user()->can('payroll.generate'),
                'can_download' => $request->user()->can('payslip.download'),
            ],
        );
    }

    public function saveSalaryStructure(Request $request, int $staffId): JsonResponse
    {
        $this->authorizePermission($request, 'payroll.generate');
        $schoolId = $this->schoolId($request);
        $staff = Staff::query()->where('school_id', $schoolId)->where('status', 'active')->findOrFail($staffId);
        $data = $request->validate([
            'basic_salary' => ['required', 'numeric', 'min:0'],
            'allowances' => ['sometimes', 'array'],
            'allowances.*.label' => ['required', 'string', 'max:100'],
            'allowances.*.amount' => ['required', 'numeric', 'min:0'],
            'deductions' => ['sometimes', 'array'],
            'deductions.*.label' => ['required', 'string', 'max:100'],
            'deductions.*.amount' => ['required', 'numeric', 'min:0'],
        ]);
        $structure = SalaryStructure::updateOrCreate(
            ['school_id' => $schoolId, 'staff_id' => $staff->id],
            [
                'basic_salary' => $data['basic_salary'],
                'allowances' => $data['allowances'] ?? [],
                'deductions' => $data['deductions'] ?? [],
                'is_active' => true,
            ],
        );

        return response()->json([
            'data' => $this->salaryStructureData($structure->fresh()),
            'message' => 'Salary structure saved.',
        ]);
    }

    public function payrolls(Request $request): JsonResponse
    {
        $this->authorizePermission($request, 'payroll.view');
        $schoolId = $this->schoolId($request);
        $filters = $request->validate([
            'month_year' => ['sometimes', 'nullable', 'string', 'regex:/^\d{4}-\d{2}$/'],
            'department_id' => ['sometimes', 'nullable', 'integer', Rule::exists('departments', 'id')->where('school_id', $schoolId)->whereNull('deleted_at')],
            'status' => ['sometimes', 'nullable', Rule::in(['draft', 'generated', 'paid'])],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);
        $query = Payroll::query()
            ->where('school_id', $schoolId)
            ->with(['staff:id,first_name,last_name,emp_id,department_id', 'staff.department:id,name'])
            ->when($filters['month_year'] ?? null, fn (Builder $builder, string $month) => $builder->where('month_year', $month))
            ->when($filters['department_id'] ?? null, fn (Builder $builder, int $departmentId) => $builder
                ->whereHas('staff', fn (Builder $staffQuery) => $staffQuery->where('department_id', $departmentId)))
            ->when($filters['status'] ?? null, fn (Builder $builder, string $status) => $builder->where('status', $status))
            ->latest();

        $paginator = $query->paginate($filters['per_page'] ?? 20)->appends($filters);

        $statsQuery = Payroll::query()->where('school_id', $schoolId)
            ->when($filters['month_year'] ?? null, fn (Builder $builder, string $month) => $builder->where('month_year', $month));

        $stats = [
            'total_net' => (float) (clone $statsQuery)->sum('net_salary'),
            'paid_count' => (clone $statsQuery)->where('status', 'paid')->count(),
            'draft_count' => (clone $statsQuery)->where('status', 'draft')->count(),
            'generated_count' => (clone $statsQuery)->where('status', 'generated')->count(),
        ];

        return $this->paginated(
            $paginator,
            fn (Payroll $payroll): array => $this->payrollData($payroll),
            [
                'can_view' => true,
                'can_generate' => $request->user()->can('payroll.generate'),
                'can_mark_paid' => $request->user()->can('payroll.generate'),
                'can_download' => $request->user()->can('payslip.download'),
            ],
            $stats,
        );
    }

    public function showPayroll(Request $request, int $payrollId): JsonResponse
    {
        $this->authorizePermission($request, 'payroll.view');
        $payroll = Payroll::query()
            ->where('school_id', $this->schoolId($request))
            ->with(['staff.department:id,name', 'staff.designation:id,name'])
            ->findOrFail($payrollId);

        return response()->json([
            'data' => $this->payrollData($payroll),
            'capabilities' => [
                'can_download' => $request->user()->can('payslip.download'),
                'can_mark_paid' => $request->user()->can('payroll.generate'),
            ],
            'message' => 'Payroll loaded.',
        ]);
    }

    public function generatePayroll(Request $request): JsonResponse
    {
        $this->authorizePermission($request, 'payroll.generate');
        $schoolId = $this->schoolId($request);
        $data = $request->validate([
            'month_year' => ['required', 'string', 'regex:/^\d{4}-\d{2}$/'],
            'department_id' => ['sometimes', 'nullable', 'integer', Rule::exists('departments', 'id')->where('school_id', $schoolId)->whereNull('deleted_at')],
            'working_days' => ['required', 'integer', 'min:1', 'max:31'],
        ]);

        $staff = Staff::query()
            ->with('salaryStructure')
            ->where('school_id', $schoolId)
            ->where('status', 'active')
            ->when($data['department_id'] ?? null, fn (Builder $builder, int $departmentId) => $builder
                ->where('department_id', $departmentId))
            ->get();

        $generated = 0;
        [$year, $month] = explode('-', $data['month_year']);
        DB::transaction(function () use ($staff, $schoolId, $data, $year, $month, &$generated): void {
            foreach ($staff as $member) {
                $structure = $member->salaryStructure;
                if (! $structure) {
                    continue;
                }

                $presentDays = Attendance::query()
                    ->where('school_id', $schoolId)
                    ->where('attendable_type', Staff::class)
                    ->where('attendable_id', $member->id)
                    ->whereYear('date', $year)
                    ->whereMonth('date', $month)
                    ->whereIn('status', ['present', 'late'])
                    ->count();
                if ($presentDays === 0) {
                    $presentDays = (int) $data['working_days'];
                }

                $workingDays = (int) $data['working_days'];
                $perDaySalary = $structure->net_salary / $workingDays;
                $leaveDays = max(0, $workingDays - $presentDays);
                $deduction = $structure->total_deductions + ($leaveDays > 0 ? $perDaySalary * $leaveDays : 0);
                $netSalary = round((float) $structure->basic_salary + $structure->total_allowances - $deduction, 2);

                Payroll::updateOrCreate(
                    ['school_id' => $schoolId, 'staff_id' => $member->id, 'month_year' => $data['month_year']],
                    [
                        'basic_salary' => $structure->basic_salary,
                        'total_allowances' => $structure->total_allowances,
                        'total_deductions' => $structure->total_deductions,
                        'net_salary' => max(0, $netSalary),
                        'working_days' => $workingDays,
                        'present_days' => $presentDays,
                        'leave_days' => $leaveDays,
                        'allowances_snapshot' => $structure->allowances,
                        'deductions_snapshot' => $structure->deductions,
                        'status' => 'generated',
                    ],
                );
                $generated++;
            }
        });

        return response()->json([
            'data' => ['generated_count' => $generated],
            'message' => "Payroll generated for {$generated} staff members.",
        ]);
    }

    public function markPayrollPaid(Request $request, int $payrollId): JsonResponse
    {
        $this->authorizePermission($request, 'payroll.generate');
        $payroll = Payroll::query()
            ->where('school_id', $this->schoolId($request))
            ->findOrFail($payrollId);
        $payroll->update([
            'status' => 'paid',
            'paid_on' => now()->toDateString(),
        ]);

        return response()->json([
            'data' => $this->payrollData($payroll->fresh()->load(['staff.department', 'staff.designation'])),
            'message' => 'Payroll marked as paid.',
        ]);
    }

    private function leaveQuery(int $schoolId, User $user): Builder
    {
        $query = LeaveRequest::query()
            ->where('school_id', $schoolId)
            ->with(['staff.department', 'leaveType', 'approvedBy']);
        if (! $user->can('leave.approve')) {
            $ownStaff = $this->ownStaff($user);
            $query->when($ownStaff, fn (Builder $builder) => $builder->where('staff_id', $ownStaff->id));
            if (! $ownStaff) {
                $query->whereRaw('1 = 0');
            }
        }

        return $query;
    }

    private function ownStaff(User $user): ?Staff
    {
        return Staff::query()->where('school_id', $user->school_id)->where('user_id', $user->id)->first();
    }

    private function countWeekdays(Carbon $start, Carbon $end): int
    {
        $days = 0;
        for ($date = $start->copy(); $date->lte($end); $date->addDay()) {
            if (! $date->isWeekend()) {
                $days++;
            }
        }

        return $days;
    }

    private function leaveTypeData(LeaveType $type): array
    {
        return [
            'id' => $type->id,
            'name' => $type->name,
            'max_days_per_year' => $type->max_days_per_year,
            'is_paid' => $type->is_paid,
            'description' => $type->description,
            'is_active' => $type->is_active,
        ];
    }

    private function leaveData(LeaveRequest $leave): array
    {
        $staff = $leave->staff;

        return [
            'id' => $leave->id,
            'staff_id' => $leave->staff_id,
            'leave_type_id' => $leave->leave_type_id,
            'start_date' => $leave->start_date->toDateString(),
            'end_date' => $leave->end_date->toDateString(),
            'days' => $leave->days,
            'reason' => $leave->reason,
            'status' => $leave->status,
            'approval_note' => $leave->approval_note,
            'actioned_at' => $leave->actioned_at?->toISOString(),
            'staff' => $staff ? [
                'id' => $staff->id,
                'full_name' => trim($staff->first_name.' '.$staff->last_name),
                'emp_id' => $staff->emp_id,
                'department' => $staff->department ? ['id' => $staff->department->id, 'name' => $staff->department->name] : null,
            ] : null,
            'leave_type' => $leave->leaveType ? [
                'id' => $leave->leaveType->id,
                'name' => $leave->leaveType->name,
                'is_paid' => $leave->leaveType->is_paid,
            ] : null,
            'approved_by' => $leave->approvedBy ? ['id' => $leave->approvedBy->id, 'name' => $leave->approvedBy->name] : null,
        ];
    }

    private function salaryStructureData(?SalaryStructure $structure): ?array
    {
        if (! $structure) {
            return null;
        }

        return [
            'basic_salary' => (float) $structure->basic_salary,
            'allowances' => $structure->allowances ?? [],
            'deductions' => $structure->deductions ?? [],
            'gross_salary' => $structure->gross_salary,
            'total_allowances' => $structure->total_allowances,
            'total_deductions' => $structure->total_deductions,
            'net_salary' => $structure->net_salary,
        ];
    }

    private function payrollData(Payroll $payroll): array
    {
        $staff = $payroll->staff;

        return [
            'id' => $payroll->id,
            'staff_id' => $payroll->staff_id,
            'month_year' => $payroll->month_year,
            'basic_salary' => (float) $payroll->basic_salary,
            'total_allowances' => (float) $payroll->total_allowances,
            'total_deductions' => (float) $payroll->total_deductions,
            'net_salary' => (float) $payroll->net_salary,
            'working_days' => $payroll->working_days,
            'present_days' => $payroll->present_days,
            'leave_days' => $payroll->leave_days,
            'allowances_snapshot' => $payroll->allowances_snapshot ?? [],
            'deductions_snapshot' => $payroll->deductions_snapshot ?? [],
            'status' => $payroll->status,
            'paid_on' => $payroll->paid_on?->toDateString(),
            'note' => $payroll->note,
            'staff' => $staff ? [
                'id' => $staff->id,
                'full_name' => trim($staff->first_name.' '.$staff->last_name),
                'emp_id' => $staff->emp_id,
                'department' => $staff->department ? ['id' => $staff->department->id, 'name' => $staff->department->name] : null,
                'designation' => $staff->designation ? ['id' => $staff->designation->id, 'name' => $staff->designation->name] : null,
            ] : null,
        ];
    }

    private function leaveCapabilities(User $user): array
    {
        return [
            'can_view' => $user->can('leave.view'),
            'can_apply' => $user->can('leave.apply'),
            'can_approve' => $user->can('leave.approve'),
            'can_manage_types' => $user->can('leave.approve'),
        ];
    }

    private function paginated($paginator, callable $present, array $capabilities, ?array $stats = null): JsonResponse
    {
        $payload = [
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
            'message' => 'Records loaded.',
        ];
        if ($stats !== null) {
            $payload['stats'] = $stats;
        }

        return response()->json($payload);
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
