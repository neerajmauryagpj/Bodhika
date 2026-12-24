<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Announcement;
use App\Models\Attendance;
use App\Models\FeePayment;
use App\Models\Guardian;
use App\Models\Homework;
use App\Models\Staff;
use App\Models\Student;
use App\Models\SchoolClass;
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
                ['label' => 'Attendance', 'value' => $attendancePercent === null ? '—' : $attendancePercent . '%'],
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
                ['label' => 'Attendance', 'value' => $attendancePercent === null ? '—' : $attendancePercent . '%'],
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
            ->unique(fn (Timetable $period) => $period->class_id . ':' . ($period->section_id ?? 0))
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
                ['label' => 'Attendance', 'value' => $attendancePercent === null ? '—' : $attendancePercent . '%'],
                ['label' => 'Homework', 'value' => $pendingHomework],
            ],
            'assigned' => true,
            'classes' => $classes,
        ];
    }

    private function adminDashboard(int $schoolId): array
    {
        $totalStudents = Student::where('school_id', $schoolId)->count();
        $totalTeachers = Staff::where('school_id', $schoolId)
            ->whereHas('user.roles', fn ($query) => $query
                ->where('name', 'teacher')
                ->where('guard_name', 'web'))
            ->count();
        $totalClasses = SchoolClass::where('school_id', $schoolId)->count();

        $pendingFees = (float) FeePayment::where('school_id', $schoolId)
            ->whereIn('status', ['pending', 'partial', 'overdue'])
            ->get(['amount_due', 'amount_paid'])
            ->sum(fn ($fee) => (float) $fee->amount_due - (float) $fee->amount_paid);

        return [
            'role' => 'school-admin',
            'metrics' => [
                ['label' => 'Students', 'value' => $totalStudents],
                ['label' => 'Teachers', 'value' => $totalTeachers],
                ['label' => 'Classes', 'value' => $totalClasses],
                ['label' => 'Fees Dues', 'value' => number_format($pendingFees, 2, '.', '')],
            ],
        ];
    }
}
