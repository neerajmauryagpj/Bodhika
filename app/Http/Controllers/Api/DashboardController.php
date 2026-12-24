<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AdmissionInquiry;
use App\Models\Announcement;
use App\Models\Attendance;
use App\Models\FeePayment;
use App\Models\Guardian;
use App\Models\Homework;
use App\Models\HomeworkSubmission;
use App\Models\SchoolClass;
use App\Models\Staff;
use App\Models\Student;
use App\Models\Timetable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class DashboardController extends Controller
{
    public function show(Request $request): JsonResponse
    {
        $user = $request->user();
        $role = $user->getRoleNames()->first();
        $schoolId = $user->school_id;

        if (! $schoolId) {
            return response()->json([
                'message' => 'A school context is required for this account.',
            ], 403);
        }

        $payload = match ($role) {
            'parent' => $this->parentDashboard($user, (int) $schoolId),
            'student' => $this->studentDashboard($user, (int) $schoolId),
            'teacher' => $this->teacherDashboard($user, (int) $schoolId),
            'school-admin', 'principal' => $this->adminDashboard((int) $schoolId),
            default => null,
        };

        if ($payload === null) {
            return response()->json([
                'message' => 'This role is not enabled for the mobile dashboard.',
            ], 403);
        }

        return response()->json([
            'data' => $payload,
        ]);
    }

    private function parentDashboard($user, int $schoolId): array
    {
        $guardian = Guardian::withoutGlobalScopes()
            ->where('school_id', $schoolId)
            ->where('user_id', $user->id)
            ->first();

        if (! $guardian) {
            return [
                'role' => 'parent',
                'metrics' => [
                    ['label' => 'Linked children', 'value' => 0],
                    ['label' => 'Attendance', 'value' => '—'],
                    ['label' => 'Fees due', 'value' => '—'],
                    ['label' => 'New notices', 'value' => 0],
                ],
                'children' => [],
                'linked' => false,
            ];
        }

        $children = Student::withoutGlobalScopes()
            ->where('school_id', $schoolId)
            ->where('guardian_id', $guardian->id)
            ->with(['schoolClass:id,name', 'section:id,name'])
            ->get();

        $childIds = $children->pluck('id');
        $feeBalance = $childIds->isEmpty()
            ? 0
            : (float) FeePayment::where('school_id', $schoolId)
                ->whereIn('student_id', $childIds)
                ->get(['amount_due', 'amount_paid'])
                ->sum(fn ($fee) => (float) $fee->amount_due - (float) $fee->amount_paid);

        $attendanceRows = $childIds->isEmpty()
            ? collect()
            : Attendance::where('school_id', $schoolId)
                ->where('attendable_type', Student::class)
                ->whereIn('attendable_id', $childIds)
                ->whereMonth('date', now()->month)
                ->whereYear('date', now()->year)
                ->get(['status']);

        $attendancePercent = $attendanceRows->count()
            ? (int) round($attendanceRows->where('status', 'present')->count() / $attendanceRows->count() * 100)
            : null;

        $noticeCount = Announcement::where('school_id', $schoolId)
            ->where(fn ($query) => $query->where('audience', 'all')->orWhere('audience', 'parents'))
            ->count();

        return [
            'role' => 'parent',
            'metrics' => [
                ['label' => 'Linked children', 'value' => $children->count()],
                ['label' => 'Attendance', 'value' => $attendancePercent === null ? '—' : $attendancePercent.'%'],
                ['label' => 'Fees due', 'value' => number_format($feeBalance, 2, '.', '')],
                ['label' => 'New notices', 'value' => $noticeCount],
            ],
            'children' => $children->map(fn (Student $student) => [
                'id' => $student->id,
                'name' => $student->full_name,
                'admission_no' => $student->admission_no,
                'class' => $student->schoolClass?->name,
                'section' => $student->section?->name,
            ])->values(),
            'linked' => true,
        ];
    }

    private function studentDashboard($user, int $schoolId): array
    {
        $student = Student::withoutGlobalScopes()
            ->where('school_id', $schoolId)
            ->where('user_id', $user->id)
            ->with(['schoolClass:id,name', 'section:id,name'])
            ->first();

        if (! $student) {
            return [
                'role' => 'student',
                'metrics' => [
                    ['label' => 'Attendance', 'value' => '—'],
                    ['label' => 'Homework due', 'value' => 0],
                    ['label' => 'Latest results', 'value' => '—'],
                    ['label' => 'New notices', 'value' => 0],
                ],
                'student' => null,
                'linked' => false,
            ];
        }

        $attendanceRows = Attendance::where('school_id', $schoolId)
            ->where('attendable_type', Student::class)
            ->where('attendable_id', $student->id)
            ->whereMonth('date', now()->month)
            ->whereYear('date', now()->year)
            ->get(['status']);

        $attendancePercent = $attendanceRows->count()
            ? (int) round($attendanceRows->where('status', 'present')->count() / $attendanceRows->count() * 100)
            : null;

        $homeworkDue = Homework::where('school_id', $schoolId)
            ->where('class_id', $student->class_id)
            ->where('is_active', true)
            ->whereDate('due_date', '>=', now()->toDateString())
            ->count();

        $noticeCount = Announcement::where('school_id', $schoolId)
            ->where(fn ($query) => $query
                ->where('audience', 'all')
                ->orWhere('audience', 'students')
                ->orWhere(fn ($classQuery) => $classQuery
                    ->where('audience', 'class')
                    ->where('class_id', $student->class_id)))
            ->count();

        $today = strtolower(now()->format('l'));
        $timetable = Timetable::where('school_id', $schoolId)
            ->where('class_id', $student->class_id)
            ->when($student->section_id, fn ($query, $sectionId) => $query->where('section_id', $sectionId))
            ->where('day_of_week', $today)
            ->with('subject:id,name')
            ->orderBy('start_time')
            ->limit(5)
            ->get()
            ->map(fn (Timetable $period) => [
                'subject' => $period->subject?->name,
                'start_time' => substr((string) $period->start_time, 0, 5),
                'end_time' => substr((string) $period->end_time, 0, 5),
                'room' => $period->room,
            ]);

        return [
            'role' => 'student',
            'metrics' => [
                ['label' => 'Attendance', 'value' => $attendancePercent === null ? '—' : $attendancePercent.'%'],
                ['label' => 'Homework due', 'value' => $homeworkDue],
                ['label' => 'Latest results', 'value' => '—'],
                ['label' => 'New notices', 'value' => $noticeCount],
            ],
            'student' => [
                'id' => $student->id,
                'name' => $student->full_name,
                'admission_no' => $student->admission_no,
                'class' => $student->schoolClass?->name,
                'section' => $student->section?->name,
            ],
            'today_timetable' => $timetable,
            'linked' => true,
        ];
    }

    private function teacherDashboard($user, int $schoolId): array
    {
        $staff = Staff::withoutGlobalScopes()
            ->where('school_id', $schoolId)
            ->where('user_id', $user->id)
            ->first();

        if (! $staff) {
            return [
                'role' => 'teacher',
                'metrics' => [
                    ['label' => 'My classes', 'value' => 0],
                    ['label' => 'Students', 'value' => 0],
                    ['label' => 'Attendance', 'value' => '—'],
                    ['label' => 'Homework', 'value' => 0],
                ],
                'assigned' => false,
                'classes' => [],
            ];
        }

        $classIds = Timetable::where('school_id', $schoolId)
            ->where('teacher_id', $staff->id)
            ->distinct()
            ->pluck('class_id');

        $studentCount = $classIds->isEmpty()
            ? 0
            : Student::where('school_id', $schoolId)->whereIn('class_id', $classIds)->count();

        $todayAttendance = Attendance::where('school_id', $schoolId)
            ->whereDate('date', now()->toDateString())
            ->where('attendable_type', Student::class)
            ->whereIn('attendable_id', Student::where('school_id', $schoolId)->whereIn('class_id', $classIds)->pluck('id'))
            ->get(['status']);

        $attendancePercent = $todayAttendance->count()
            ? (int) round($todayAttendance->where('status', 'present')->count() / $todayAttendance->count() * 100)
            : null;

        $pendingHomework = Homework::where('school_id', $schoolId)
            ->where('teacher_id', $staff->id)
            ->where('is_active', true)
            ->count();

        $classes = Timetable::where('school_id', $schoolId)
            ->where('teacher_id', $staff->id)
            ->with(['schoolClass:id,name', 'section:id,name'])
            ->get()
            ->unique(fn (Timetable $period) => $period->class_id.':'.($period->section_id ?? 0))
            ->map(fn (Timetable $period) => [
                'class_id' => $period->class_id,
                'class' => $period->schoolClass?->name,
                'section' => $period->section?->name,
            ])->values();

        return [
            'role' => 'teacher',
            'metrics' => [
                ['label' => 'My classes', 'value' => $classes->count()],
                ['label' => 'Students', 'value' => $studentCount],
                ['label' => 'Attendance', 'value' => $attendancePercent === null ? '—' : $attendancePercent.'%'],
                ['label' => 'Homework', 'value' => $pendingHomework],
            ],
            'assigned' => true,
            'classes' => $classes,
        ];
    }

    private function adminDashboard(int $schoolId): array
    {
        $totalStudents = Student::where('school_id', $schoolId)->count();
        $activeStaff = Staff::where('school_id', $schoolId)
            ->where('status', 'active')
            ->count();

        $pendingFees = (float) FeePayment::where('school_id', $schoolId)
            ->whereIn('status', ['pending', 'partial', 'overdue'])
            ->get(['amount_due', 'amount_paid'])
            ->sum(fn ($fee) => (float) $fee->amount_due - (float) $fee->amount_paid);

        $today = now()->startOfDay();
        $weekStart = $today->copy()->subDays(6);
        $studentAttendanceRows = Attendance::where('school_id', $schoolId)
            ->where('attendable_type', Student::class)
            ->whereDate('date', '>=', $weekStart->toDateString())
            ->whereDate('date', '<=', $today->toDateString())
            ->get(['date', 'status']);
        $studentAttendanceByDate = $studentAttendanceRows->groupBy(
            fn (Attendance $attendance) => $attendance->date->toDateString()
        );
        $todayAttendance = $studentAttendanceByDate->get($today->toDateString(), collect());
        $todayAttendancePercent = $todayAttendance->isEmpty()
            ? '—'
            : number_format($todayAttendance->where('status', 'present')->count() / $todayAttendance->count() * 100, 1).'%';
        $todayAttendanceOverview = [
            'present' => $todayAttendance->where('status', 'present')->count(),
            'absent' => $todayAttendance->where('status', 'absent')->count(),
            'late' => $todayAttendance->where('status', 'late')->count(),
            'leave' => $todayAttendance->where('status', 'leave')->count(),
        ];

        $firstMonth = now()->startOfMonth()->subMonths(5);
        $lastMonth = now()->endOfMonth();
        $firstMonthKey = $firstMonth->format('Y-m');
        $lastMonthKey = $lastMonth->format('Y-m');
        $feePayments = FeePayment::where('school_id', $schoolId)
            ->where(function ($query) use ($firstMonth, $lastMonth, $firstMonthKey, $lastMonthKey) {
                $query->where(function ($paymentQuery) use ($firstMonth, $lastMonth) {
                    $paymentQuery
                        ->whereDate('payment_date', '>=', $firstMonth->toDateString())
                        ->whereDate('payment_date', '<=', $lastMonth->toDateString());
                })->orWhereBetween('month_year', [$firstMonthKey, $lastMonthKey]);
            })
            ->get(['payment_date', 'month_year', 'amount_due', 'amount_paid', 'discount', 'fine']);
        $feesByMonth = $feePayments->groupBy(function (FeePayment $payment) use ($firstMonthKey, $lastMonthKey) {
            $feeMonth = (string) $payment->month_year;
            if (preg_match('/^\d{4}-\d{2}$/', $feeMonth) && $feeMonth >= $firstMonthKey && $feeMonth <= $lastMonthKey) {
                return $feeMonth;
            }

            return $payment->payment_date?->format('Y-m');
        });
        $feeComparison = collect(range(0, 5))->map(function (int $offset) use ($firstMonth, $feesByMonth) {
            $month = $firstMonth->copy()->addMonths($offset);
            $monthFees = $feesByMonth->get($month->format('Y-m'), collect());

            return [
                'label' => $month->format('M'),
                'collection' => round((float) $monthFees->sum(fn (FeePayment $payment) => (float) $payment->amount_paid), 2),
                'outstanding' => round((float) $monthFees->sum(
                    fn (FeePayment $payment) => max(
                        0,
                        (float) $payment->amount_due + (float) $payment->fine
                            - (float) $payment->discount - (float) $payment->amount_paid,
                    )
                ), 2),
            ];
        })->values();
        $currentMonthFees = (float) $feesByMonth->get(now()->format('Y-m'), collect())
            ->sum(fn (FeePayment $payment) => (float) $payment->amount_paid);

        $classes = SchoolClass::where('school_id', $schoolId)
            ->orderBy('name')
            ->get(['id', 'name']);
        $studentsByClass = Student::where('school_id', $schoolId)
            ->where('status', 'active')
            ->select('class_id')
            ->selectRaw('COUNT(*) AS student_count')
            ->groupBy('class_id')
            ->pluck('student_count', 'class_id');
        $classDistribution = $classes->map(fn (SchoolClass $class) => [
            'label' => $class->name,
            'count' => (int) $studentsByClass->get($class->id, 0),
        ])->values();

        $staffAttendanceRows = Attendance::where('school_id', $schoolId)
            ->where('attendable_type', Staff::class)
            ->whereDate('date', '>=', $weekStart->toDateString())
            ->whereDate('date', '<=', $today->toDateString())
            ->get(['date', 'status']);
        $staffAttendanceByDate = $staffAttendanceRows->groupBy(
            fn (Attendance $attendance) => $attendance->date->toDateString()
        );
        $staffAttendanceTrend = collect(range(6, 0))->map(function (int $daysAgo) use ($today, $staffAttendanceByDate) {
            $date = $today->copy()->subDays($daysAgo);
            $records = $staffAttendanceByDate->get($date->toDateString(), collect());

            return [
                'label' => $date->format('D'),
                'present' => $records->where('status', 'present')->count(),
                'absent' => $records->where('status', 'absent')->count(),
                'late' => $records->where('status', 'late')->count(),
            ];
        })->values();

        $admissions = AdmissionInquiry::where('school_id', $schoolId)
            ->whereDate('created_at', '>=', $firstMonth->toDateString())
            ->whereDate('created_at', '<=', $lastMonth->toDateString())
            ->get(['created_at', 'status', 'converted_student_id']);
        $admissionsByMonth = $admissions->groupBy(
            fn (AdmissionInquiry $inquiry) => $inquiry->created_at->format('Y-m')
        );
        $admissionAnalytics = collect(range(0, 5))->map(function (int $offset) use ($firstMonth, $admissionsByMonth) {
            $month = $firstMonth->copy()->addMonths($offset);
            $monthInquiries = $admissionsByMonth->get($month->format('Y-m'), collect());

            return [
                'label' => $month->format('M'),
                'inquiries' => $monthInquiries->count(),
                'admitted' => $monthInquiries->filter(
                    fn (AdmissionInquiry $inquiry) => $inquiry->status === 'admitted' || $inquiry->converted_student_id !== null
                )->count(),
            ];
        })->values();

        $homeworkAssignments = Homework::where('school_id', $schoolId)
            ->where('is_active', true)
            ->get(['id', 'class_id', 'due_date']);
        $submissionsByHomework = HomeworkSubmission::where('school_id', $schoolId)
            ->whereIn('homework_id', $homeworkAssignments->pluck('id'))
            ->select('homework_id')
            ->selectRaw('COUNT(*) AS submission_count')
            ->groupBy('homework_id')
            ->pluck('submission_count', 'homework_id');
        $homeworkCompletion = [
            'assigned' => 0,
            'submitted' => 0,
            'pending' => 0,
            'overdue' => 0,
        ];
        foreach ($homeworkAssignments as $assignment) {
            $studentCount = (int) $studentsByClass->get($assignment->class_id, 0);
            $submittedCount = min($studentCount, (int) $submissionsByHomework->get($assignment->id, 0));
            $unsubmittedCount = max(0, $studentCount - $submittedCount);

            $homeworkCompletion['assigned'] += $studentCount;
            $homeworkCompletion['submitted'] += $submittedCount;
            if ($assignment->due_date->lt($today)) {
                $homeworkCompletion['overdue'] += $unsubmittedCount;
            } else {
                $homeworkCompletion['pending'] += $unsubmittedCount;
            }
        }

        $pendingHomework = Homework::where('school_id', $schoolId)
            ->where('is_active', true)
            ->whereDate('due_date', '>=', $today->toDateString())
            ->count();

        return [
            'role' => 'school-admin',
            'metrics' => [
                ['label' => 'Total Students', 'value' => $totalStudents],
                ['label' => 'Active Staff', 'value' => $activeStaff],
                ['label' => 'Today Attendance', 'value' => $todayAttendancePercent],
                ['label' => 'This Month Fees', 'value' => number_format($currentMonthFees, 2, '.', '')],
                ['label' => 'Outstanding Fees', 'value' => number_format($pendingFees, 2, '.', '')],
                ['label' => 'Homework Pending', 'value' => $pendingHomework],
            ],
            'charts' => [
                'student_attendance' => $todayAttendanceOverview,
                'fee_comparison' => $feeComparison,
                'class_distribution' => $classDistribution,
                'staff_attendance' => $staffAttendanceTrend,
                'admission_analytics' => $admissionAnalytics,
                'homework_completion' => $homeworkCompletion,
            ],
        ];
    }
}
