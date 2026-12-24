<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\FeeCategory;
use App\Models\FeePayment;
use App\Models\FeeStructure;
use App\Models\Guardian;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class FeeManagementApiController extends Controller
{
    public function feeClasses(Request $request): JsonResponse
    {
        $this->authorizePermission($request, 'fees.structure');
        $classes = SchoolClass::query()
            ->where('school_id', $this->schoolId($request))
            ->orderBy('name')
            ->get(['id', 'name']);

        return response()->json([
            'data' => $classes,
            'message' => 'Fee class options loaded.',
        ]);
    }

    public function feeStudents(Request $request): JsonResponse
    {
        $this->authorizePermission($request, 'fees.collect');
        $schoolId = $this->schoolId($request);
        $filters = $request->validate([
            'search' => ['sometimes', 'nullable', 'string', 'max:100'],
            'class_id' => ['sometimes', 'nullable', 'integer', Rule::exists('classes', 'id')->where('school_id', $schoolId)->whereNull('deleted_at')],
        ]);
        $students = Student::query()
            ->where('school_id', $schoolId)
            ->with('schoolClass:id,name')
            ->when($filters['class_id'] ?? null, fn (Builder $builder, int $classId) => $builder->where('class_id', $classId))
            ->when(trim($filters['search'] ?? '') !== '', fn (Builder $builder) => $builder
                ->where(fn (Builder $search) => $search
                    ->where('first_name', 'like', '%'.trim($filters['search']).'%')
                    ->orWhere('last_name', 'like', '%'.trim($filters['search']).'%')
                    ->orWhere('admission_no', 'like', '%'.trim($filters['search']).'%')))
            ->orderBy('first_name')
            ->orderBy('last_name')
            ->limit(100)
            ->get(['id', 'first_name', 'last_name', 'admission_no', 'class_id'])
            ->map(fn (Student $student): array => [
                'id' => $student->id,
                'full_name' => $student->full_name,
                'admission_no' => $student->admission_no,
                'class_id' => $student->class_id,
                'class' => $student->schoolClass?->name,
            ]);

        return response()->json([
            'data' => $students,
            'message' => 'Fee student options loaded.',
        ]);
    }

    public function categories(Request $request): JsonResponse
    {
        $user = $this->authorizePermission($request, 'fees.view');
        $schoolId = $this->schoolId($request);
        $filters = $request->validate([
            'search' => ['sometimes', 'nullable', 'string', 'max:100'],
            'active' => ['sometimes', 'nullable', 'boolean'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);
        $query = FeeCategory::query()
            ->where('school_id', $schoolId)
            ->withCount('feeStructures')
            ->when(trim($filters['search'] ?? '') !== '', fn (Builder $builder) => $builder
                ->where('name', 'like', '%'.trim($filters['search']).'%'))
            ->when(array_key_exists('active', $filters), fn (Builder $builder) => $builder
                ->where('is_active', filter_var($filters['active'], FILTER_VALIDATE_BOOLEAN)))
            ->orderBy('type')
            ->orderBy('name');

        return $this->paginated(
            $query->paginate($filters['per_page'] ?? 50)->appends($filters),
            fn (FeeCategory $category): array => $this->categoryData($category),
            $this->setupCapabilities($user),
            'Fee categories loaded.',
        );
    }

    public function storeCategory(Request $request): JsonResponse
    {
        $this->authorizePermission($request, 'fees.structure');
        $data = $request->validate($this->categoryRules());
        $category = FeeCategory::create($data + ['school_id' => $this->schoolId($request)]);

        return response()->json([
            'data' => $this->categoryData($category),
            'message' => 'Fee category created.',
        ], 201);
    }

    public function updateCategory(Request $request, int $categoryId): JsonResponse
    {
        $this->authorizePermission($request, 'fees.structure');
        $category = FeeCategory::query()
            ->where('school_id', $this->schoolId($request))
            ->findOrFail($categoryId);
        $category->update($request->validate($this->categoryRules()));

        return response()->json([
            'data' => $this->categoryData($category->fresh()->loadCount('feeStructures')),
            'message' => 'Fee category updated.',
        ]);
    }

    public function destroyCategory(Request $request, int $categoryId): JsonResponse
    {
        $this->authorizePermission($request, 'fees.structure');
        $category = FeeCategory::query()
            ->where('school_id', $this->schoolId($request))
            ->withCount('feeStructures')
            ->findOrFail($categoryId);

        if ($category->fee_structures_count > 0) {
            return response()->json([
                'message' => 'This fee category cannot be deleted while fee structures reference it.',
            ], 409);
        }

        $category->delete();

        return response()->json([
            'data' => ['id' => $category->id],
            'message' => 'Fee category deleted.',
        ]);
    }

    public function structures(Request $request): JsonResponse
    {
        $user = $this->authorizePermission($request, 'fees.view');
        $schoolId = $this->schoolId($request);
        $filters = $request->validate([
            'class_id' => ['sometimes', 'nullable', 'integer', Rule::exists('classes', 'id')->where('school_id', $schoolId)->whereNull('deleted_at')],
            'category_id' => ['sometimes', 'nullable', 'integer', Rule::exists('fee_categories', 'id')->where('school_id', $schoolId)->whereNull('deleted_at')],
            'academic_year' => ['sometimes', 'nullable', 'string', 'max:20'],
            'active' => ['sometimes', 'nullable', 'boolean'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);
        $query = FeeStructure::query()
            ->where('school_id', $schoolId)
            ->with(['schoolClass:id,name', 'feeCategory:id,name,type'])
            ->when($filters['class_id'] ?? null, fn (Builder $builder, int $classId) => $builder->where('class_id', $classId))
            ->when($filters['category_id'] ?? null, fn (Builder $builder, int $categoryId) => $builder->where('fee_category_id', $categoryId))
            ->when($filters['academic_year'] ?? null, fn (Builder $builder, string $academicYear) => $builder->where('academic_year', $academicYear))
            ->when(array_key_exists('active', $filters), fn (Builder $builder) => $builder
                ->where('is_active', filter_var($filters['active'], FILTER_VALIDATE_BOOLEAN)))
            ->orderByDesc('academic_year')
            ->orderBy('class_id');

        return $this->paginated(
            $query->paginate($filters['per_page'] ?? 50)->appends($filters),
            fn (FeeStructure $structure): array => $this->structureData($structure),
            [
                'can_manage' => $user->can('fees.structure'),
                'can_collect' => $user->can('fees.collect'),
            ],
            'Fee structures loaded.',
        );
    }

    public function storeStructure(Request $request): JsonResponse
    {
        $this->authorizePermission($request, 'fees.structure');
        $schoolId = $this->schoolId($request);
        $data = $request->validate($this->structureRules($schoolId));
        $structure = FeeStructure::create($data + ['school_id' => $schoolId]);
        $structure->load(['schoolClass:id,name', 'feeCategory:id,name,type']);

        return response()->json([
            'data' => $this->structureData($structure),
            'message' => 'Fee structure created.',
        ], 201);
    }

    public function updateStructure(Request $request, int $structureId): JsonResponse
    {
        $this->authorizePermission($request, 'fees.structure');
        $schoolId = $this->schoolId($request);
        $structure = FeeStructure::query()->where('school_id', $schoolId)->findOrFail($structureId);
        $data = $request->validate($this->structureRules($schoolId));
        $structure->update($data);
        $structure->load(['schoolClass:id,name', 'feeCategory:id,name,type']);

        return response()->json([
            'data' => $this->structureData($structure),
            'message' => 'Fee structure updated.',
        ]);
    }

    public function destroyStructure(Request $request, int $structureId): JsonResponse
    {
        $this->authorizePermission($request, 'fees.structure');
        $schoolId = $this->schoolId($request);
        $structure = FeeStructure::query()->where('school_id', $schoolId)->findOrFail($structureId);

        if (FeePayment::query()->where('school_id', $schoolId)->where('fee_structure_id', $structure->id)->exists()) {
            return response()->json([
                'message' => 'This fee structure cannot be deleted while fee payment records reference it.',
            ], 409);
        }

        $structure->delete();

        return response()->json([
            'data' => ['id' => $structure->id],
            'message' => 'Fee structure deleted.',
        ]);
    }

    public function payments(Request $request): JsonResponse
    {
        $user = $this->authorizePermission($request, 'fees.view');
        $schoolId = $this->schoolId($request);
        $filters = $request->validate([
            'student_id' => ['sometimes', 'nullable', 'integer', Rule::exists('students', 'id')->where('school_id', $schoolId)->whereNull('deleted_at')],
            'class_id' => ['sometimes', 'nullable', 'integer', Rule::exists('classes', 'id')->where('school_id', $schoolId)->whereNull('deleted_at')],
            'status' => ['sometimes', 'nullable', Rule::in(['paid', 'partial', 'pending', 'overdue'])],
            'month_year' => ['sometimes', 'nullable', 'string', 'max:10'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);
        $query = FeePayment::query()
            ->where('school_id', $schoolId)
            ->with([
                'student:id,first_name,last_name,admission_no,class_id',
                'student.schoolClass:id,name',
                'feeStructure:id,fee_category_id,academic_year,frequency',
                'feeStructure.feeCategory:id,name,type',
            ])
            ->when($filters['student_id'] ?? null, fn (Builder $builder, int $studentId) => $builder->where('student_id', $studentId))
            ->when($filters['class_id'] ?? null, fn (Builder $builder, int $classId) => $builder
                ->whereHas('student', fn (Builder $studentQuery) => $studentQuery->where('class_id', $classId)))
            ->when($filters['status'] ?? null, fn (Builder $builder, string $status) => $builder->where('status', $status))
            ->when($filters['month_year'] ?? null, fn (Builder $builder, string $monthYear) => $builder->where('month_year', $monthYear))
            ->latest();
        $paginator = $query->paginate($filters['per_page'] ?? 25)->appends($filters);

        $statsQuery = FeePayment::query()->where('school_id', $schoolId);
        $totalOutstanding = 0.0;
        (clone $statsQuery)
            ->whereIn('status', ['pending', 'partial', 'overdue'])
            ->select(['id', 'amount_due', 'fine', 'discount', 'amount_paid'])
            ->chunkById(1000, function ($payments) use (&$totalOutstanding): void {
                $totalOutstanding += $payments->sum(
                    fn (FeePayment $payment): float => max(0, $payment->balance),
                );
            });
        $stats = [
            'total_collected' => (float) (clone $statsQuery)->whereIn('status', ['paid', 'partial'])->sum('amount_paid'),
            'total_outstanding' => round($totalOutstanding, 2),
            'paid_count' => (clone $statsQuery)->where('status', 'paid')->count(),
            'pending_count' => (clone $statsQuery)->whereIn('status', ['pending', 'overdue'])->count(),
        ];

        return $this->paginated(
            $paginator,
            fn (FeePayment $payment): array => $this->paymentData($payment),
            [
                'can_collect' => $user->can('fees.collect'),
                'can_view_reports' => $user->can('fees.reports'),
            ],
            'Fee payments loaded.',
            $stats,
        );
    }

    public function showPayment(Request $request, int $paymentId): JsonResponse
    {
        $this->authorizePermission($request, 'fees.view');
        $payment = FeePayment::query()
            ->where('school_id', $this->schoolId($request))
            ->with([
                'student:id,first_name,last_name,admission_no,class_id',
                'student.schoolClass:id,name',
                'feeStructure:id,fee_category_id,academic_year,frequency',
                'feeStructure.feeCategory:id,name,type',
            ])
            ->findOrFail($paymentId);

        return response()->json([
            'data' => $this->paymentData($payment),
            'message' => 'Payment receipt loaded.',
        ]);
    }

    public function collectPayment(Request $request): JsonResponse
    {
        $this->authorizePermission($request, 'fees.collect');
        $schoolId = $this->schoolId($request);
        $data = $request->validate([
            'student_id' => ['required', 'integer', Rule::exists('students', 'id')->where('school_id', $schoolId)->whereNull('deleted_at')],
            'fee_structure_id' => ['required', 'integer', Rule::exists('fee_structures', 'id')->where('school_id', $schoolId)->where('is_active', true)->whereNull('deleted_at')],
            'amount_paid' => ['required', 'numeric', 'min:0', 'max:99999999.99'],
            'discount' => ['sometimes', 'numeric', 'min:0', 'max:99999999.99'],
            'fine' => ['sometimes', 'numeric', 'min:0', 'max:99999999.99'],
            'payment_date' => ['required', 'date'],
            'month_year' => ['nullable', 'string', 'max:10'],
            'method' => ['required', Rule::in(['cash', 'card', 'online', 'bkash', 'nagad', 'rocket'])],
            'note' => ['nullable', 'string', 'max:500'],
        ]);

        $student = Student::query()->where('school_id', $schoolId)->findOrFail($data['student_id']);
        $structure = FeeStructure::query()
            ->where('school_id', $schoolId)
            ->where('class_id', $student->class_id)
            ->where('is_active', true)
            ->with('feeCategory:id,name,type')
            ->findOrFail($data['fee_structure_id']);
        $discount = round((float) ($data['discount'] ?? 0), 2);
        $fine = round((float) ($data['fine'] ?? 0), 2);
        $amountDue = round((float) $structure->amount, 2);
        $netDue = round($amountDue + $fine - $discount, 2);

        abort_if($discount > $amountDue + $fine, 422, 'The discount cannot exceed the fee amount and fine.');
        abort_if(round((float) $data['amount_paid'], 2) > $netDue, 422, 'The amount paid cannot exceed the net fee due.');

        $payment = DB::transaction(function () use ($data, $schoolId, $student, $structure, $amountDue, $discount, $fine, $netDue): FeePayment {
            $amountPaid = round((float) $data['amount_paid'], 2);
            $balance = round($netDue - $amountPaid, 2);
            $status = $balance <= 0
                ? 'paid'
                : ($amountPaid > 0 ? 'partial' : 'pending');

            return FeePayment::create([
                'school_id' => $schoolId,
                'student_id' => $student->id,
                'fee_structure_id' => $structure->id,
                'amount_due' => $amountDue,
                'amount_paid' => $amountPaid,
                'discount' => $discount,
                'fine' => $fine,
                'payment_date' => $data['payment_date'],
                'month_year' => $data['month_year'] ?? null,
                'method' => $data['method'],
                'status' => $status,
                'note' => $data['note'] ?? null,
            ]);
        });
        $payment->load([
            'student:id,first_name,last_name,admission_no,class_id',
            'student.schoolClass:id,name',
            'feeStructure:id,fee_category_id,academic_year,frequency',
            'feeStructure.feeCategory:id,name,type',
        ]);

        return response()->json([
            'data' => $this->paymentData($payment),
            'message' => 'Fee payment recorded.',
        ], 201);
    }

    public function studentLedger(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User && $user->hasRole('student'), 403);
        $student = Student::query()
            ->where('school_id', $this->schoolId($request))
            ->where('user_id', $user->id)
            ->with(['schoolClass:id,name'])
            ->first();

        return response()->json([
            'data' => $student ? $this->ledgerData($student) : [
                'linked' => false,
                'student' => null,
                'summary' => ['total_due' => 0, 'total_paid' => 0, 'balance' => 0],
                'payments' => [],
            ],
            'message' => $student ? 'Student fee ledger loaded.' : 'No student profile is linked to this account.',
        ]);
    }

    public function parentLedger(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User && $user->hasRole('parent'), 403);
        $guardian = Guardian::query()
            ->where('school_id', $this->schoolId($request))
            ->where('user_id', $user->id)
            ->with(['students.schoolClass:id,name'])
            ->first();

        return response()->json([
            'data' => [
                'linked' => (bool) $guardian,
                'children' => $guardian
                    ? $guardian->students->map(fn (Student $student): array => $this->ledgerData($student))->values()
                    : [],
            ],
            'message' => $guardian ? 'Family fee ledgers loaded.' : 'No guardian profile is linked to this account.',
        ]);
    }

    private function ledgerData(Student $student): array
    {
        $payments = FeePayment::query()
            ->where('school_id', $student->school_id)
            ->where('student_id', $student->id)
            ->with(['feeStructure:id,fee_category_id,academic_year,frequency', 'feeStructure.feeCategory:id,name,type'])
            ->orderByDesc('payment_date')
            ->orderByDesc('id')
            ->get();
        $summary = [
            'total_due' => round($payments->sum(fn (FeePayment $payment): float => (float) $payment->amount_due + (float) $payment->fine - (float) $payment->discount), 2),
            'total_paid' => round((float) $payments->sum('amount_paid'), 2),
            'balance' => round((float) $payments->sum(fn (FeePayment $payment): float => max(0, $payment->balance)), 2),
        ];

        return [
            'linked' => true,
            'student' => [
                'id' => $student->id,
                'full_name' => $student->full_name,
                'admission_no' => $student->admission_no,
                'class' => $student->schoolClass?->name,
            ],
            'summary' => $summary,
            'payments' => $payments->map(fn (FeePayment $payment): array => $this->familyPaymentData($payment))->values(),
        ];
    }

    private function familyPaymentData(FeePayment $payment): array
    {
        $data = $this->paymentData($payment);
        unset($data['note']);

        return $data;
    }

    private function categoryRules(): array
    {
        return [
            'name' => ['required', 'string', 'max:100'],
            'type' => ['required', Rule::in(['tuition', 'transport', 'library', 'exam', 'hostel', 'sports', 'other'])],
            'description' => ['nullable', 'string', 'max:255'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }

    private function structureRules(int $schoolId): array
    {
        return [
            'class_id' => ['required', 'integer', Rule::exists('classes', 'id')->where('school_id', $schoolId)->whereNull('deleted_at')],
            'fee_category_id' => ['required', 'integer', Rule::exists('fee_categories', 'id')->where('school_id', $schoolId)->where('is_active', true)->whereNull('deleted_at')],
            'academic_year' => ['required', 'string', 'max:20'],
            'amount' => ['required', 'numeric', 'min:0', 'max:99999999.99'],
            'due_date' => ['nullable', 'date'],
            'frequency' => ['required', Rule::in(['monthly', 'quarterly', 'annual', 'one_time'])],
            'description' => ['nullable', 'string', 'max:500'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }

    private function categoryData(FeeCategory $category): array
    {
        return [
            'id' => $category->id,
            'name' => $category->name,
            'type' => $category->type,
            'description' => $category->description,
            'is_active' => $category->is_active,
            'fee_structures_count' => (int) ($category->fee_structures_count ?? 0),
        ];
    }

    private function structureData(FeeStructure $structure): array
    {
        return [
            'id' => $structure->id,
            'class_id' => $structure->class_id,
            'fee_category_id' => $structure->fee_category_id,
            'academic_year' => $structure->academic_year,
            'amount' => (float) $structure->amount,
            'due_date' => $structure->due_date?->toDateString(),
            'frequency' => $structure->frequency,
            'description' => $structure->description,
            'is_active' => $structure->is_active,
            'school_class' => $structure->schoolClass
                ? ['id' => $structure->schoolClass->id, 'name' => $structure->schoolClass->name]
                : null,
            'fee_category' => $structure->feeCategory
                ? ['id' => $structure->feeCategory->id, 'name' => $structure->feeCategory->name, 'type' => $structure->feeCategory->type]
                : null,
        ];
    }

    private function paymentData(FeePayment $payment): array
    {
        $student = $payment->student;

        return [
            'id' => $payment->id,
            'receipt_no' => $payment->receipt_no,
            'student_id' => $payment->student_id,
            'fee_structure_id' => $payment->fee_structure_id,
            'amount_due' => (float) $payment->amount_due,
            'amount_paid' => (float) $payment->amount_paid,
            'discount' => (float) $payment->discount,
            'fine' => (float) $payment->fine,
            'balance' => round($payment->balance, 2),
            'payment_date' => $payment->payment_date?->toDateString(),
            'month_year' => $payment->month_year,
            'method' => $payment->method,
            'status' => $payment->status,
            'note' => $payment->note,
            'student' => $student ? [
                'id' => $student->id,
                'full_name' => $student->full_name,
                'admission_no' => $student->admission_no,
                'school_class' => $student->schoolClass
                    ? ['id' => $student->schoolClass->id, 'name' => $student->schoolClass->name]
                    : null,
            ] : null,
            'fee_structure' => $payment->feeStructure
                ? [
                    'academic_year' => $payment->feeStructure->academic_year,
                    'frequency' => $payment->feeStructure->frequency,
                    'fee_category' => $payment->feeStructure->feeCategory
                        ? [
                            'id' => $payment->feeStructure->feeCategory->id,
                            'name' => $payment->feeStructure->feeCategory->name,
                            'type' => $payment->feeStructure->feeCategory->type,
                        ]
                        : null,
                ]
                : null,
        ];
    }

    private function setupCapabilities(User $user): array
    {
        return [
            'can_manage' => $user->can('fees.structure'),
            'can_collect' => $user->can('fees.collect'),
        ];
    }

    private function paginated(
        LengthAwarePaginator $paginator,
        callable $present,
        array $capabilities,
        string $message,
        ?array $stats = null,
    ): JsonResponse {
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
            'message' => $message,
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
