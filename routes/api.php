<?php

use App\Http\Controllers\Api\AttendanceApiController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\DashboardController;
use App\Http\Controllers\Api\ExaminationApiController;
use App\Http\Controllers\Api\FeeManagementApiController;
use App\Http\Controllers\Api\HrOperationsApiController;
use App\Http\Controllers\Api\HrOrganizationApiController;
use App\Http\Controllers\Api\LearningManagementApiController;
use App\Http\Controllers\Api\SchoolSetupController;
use App\Http\Controllers\Api\StaffDirectoryController;
use App\Http\Controllers\Api\StudentDirectoryController;
use App\Http\Controllers\Api\TimetableApiController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Version 1 API routes
|--------------------------------------------------------------------------
*/
Route::prefix('v1')->group(function () {
    /*
    |--------------------------------------------------------------------------
    | Public authentication routes
    |--------------------------------------------------------------------------
    */
    Route::prefix('auth')->group(function () {
        Route::post('login', [AuthController::class, 'login'])
            ->middleware('throttle:5,1');
        Route::post('forgot-password', [AuthController::class, 'forgotPassword'])
            ->middleware('throttle:3,1');
        Route::post('reset-password', [AuthController::class, 'resetPassword'])
            ->middleware('throttle:5,1');
    });

    Route::get('files/homework/{homeworkId}', [LearningManagementApiController::class, 'downloadHomeworkAttachment'])
        ->middleware(['signed', 'throttle:30,1'])
        ->whereNumber('homeworkId')
        ->name('api.v1.learning.homework-file');
    Route::get('files/syllabi/{syllabusId}', [LearningManagementApiController::class, 'downloadSyllabusFile'])
        ->middleware(['signed', 'throttle:30,1'])
        ->whereNumber('syllabusId')
        ->name('api.v1.learning.syllabus-file');

    /*
    |--------------------------------------------------------------------------
    | Authenticated routes
    |--------------------------------------------------------------------------
    */
    Route::middleware('auth:sanctum')->group(function () {
        Route::get('me', [AuthController::class, 'me']);
        Route::post('auth/logout', [AuthController::class, 'logout']);
        Route::get('dashboard', [DashboardController::class, 'show']);

        Route::prefix('student')
            ->middleware('role:student')
            ->group(function () {
                Route::get('timetable', [TimetableApiController::class, 'student']);
                Route::get('attendance', [AttendanceApiController::class, 'studentHistory']);
                Route::get('results', [ExaminationApiController::class, 'studentResults']);
                Route::get('fees', [FeeManagementApiController::class, 'studentLedger']);
                Route::get('learning', [LearningManagementApiController::class, 'studentLearning']);
            });

        Route::prefix('parent')
            ->middleware('role:parent')
            ->group(function () {
                Route::get('attendance', [AttendanceApiController::class, 'parentHistory']);
                Route::get('results', [ExaminationApiController::class, 'parentResults']);
                Route::get('fees', [FeeManagementApiController::class, 'parentLedger']);
                Route::get('learning', [LearningManagementApiController::class, 'parentLearning']);
            });

        Route::prefix('teacher')
            ->middleware('role:teacher')
            ->group(function () {
                Route::get('timetable', [TimetableApiController::class, 'teacher']);
            });

        /*
        |--------------------------------------------------------------------------
        | School and setup routes (same role middleware as web.php)
        |--------------------------------------------------------------------------
        | The controller's shared authorization concern checks per-action permissions.
        |--------------------------------------------------------------------------
        */
        $schoolSetupResources = ['classes', 'sections', 'subjects', 'shifts', 'holidays'];

        Route::prefix('school')
            ->middleware('role:super-admin|school-admin|principal|teacher|accountant|librarian')
            ->group(function () use ($schoolSetupResources) {
                Route::get('fees/classes', [FeeManagementApiController::class, 'feeClasses']);
                Route::get('fees/students', [FeeManagementApiController::class, 'feeStudents']);
                Route::get('fees/categories', [FeeManagementApiController::class, 'categories']);
                Route::post('fees/categories', [FeeManagementApiController::class, 'storeCategory']);
                Route::put('fees/categories/{categoryId}', [FeeManagementApiController::class, 'updateCategory'])
                    ->whereNumber('categoryId');
                Route::delete('fees/categories/{categoryId}', [FeeManagementApiController::class, 'destroyCategory'])
                    ->whereNumber('categoryId');
                Route::get('fees/structures', [FeeManagementApiController::class, 'structures']);
                Route::post('fees/structures', [FeeManagementApiController::class, 'storeStructure']);
                Route::put('fees/structures/{structureId}', [FeeManagementApiController::class, 'updateStructure'])
                    ->whereNumber('structureId');
                Route::delete('fees/structures/{structureId}', [FeeManagementApiController::class, 'destroyStructure'])
                    ->whereNumber('structureId');
                Route::get('fees/payments', [FeeManagementApiController::class, 'payments']);
                Route::post('fees/payments', [FeeManagementApiController::class, 'collectPayment'])
                    ->middleware('throttle:30,1');
                Route::get('fees/payments/{paymentId}', [FeeManagementApiController::class, 'showPayment'])
                    ->whereNumber('paymentId');

                /*
                |--------------------------------------------------------------------------
                | Timetable and attendance
                |--------------------------------------------------------------------------
                */
                Route::get('timetable', [TimetableApiController::class, 'school']);
                Route::get('timetable/teachers', [TimetableApiController::class, 'teachers']);
                Route::get('timetable/teachers/{teacherId}', [TimetableApiController::class, 'teacherSchedule'])
                    ->whereNumber('teacherId');
                Route::post('timetable', [TimetableApiController::class, 'store']);
                Route::put('timetable/{periodId}', [TimetableApiController::class, 'update'])
                    ->whereNumber('periodId');
                Route::delete('timetable/{periodId}', [TimetableApiController::class, 'destroy'])
                    ->whereNumber('periodId');
                Route::get('attendance/staff', [AttendanceApiController::class, 'staffRoster']);
                Route::post('attendance/staff', [AttendanceApiController::class, 'staffStore']);
                Route::get('attendance', [AttendanceApiController::class, 'roster']);
                Route::post('attendance', [AttendanceApiController::class, 'store']);

                /*
                |--------------------------------------------------------------------------
                | Learning management
                |--------------------------------------------------------------------------
                */
                Route::get('learning/options', [LearningManagementApiController::class, 'options']);
                Route::get('homework', [LearningManagementApiController::class, 'homework']);
                Route::post('homework', [LearningManagementApiController::class, 'storeHomework']);
                Route::get('homework/{homeworkId}', [LearningManagementApiController::class, 'showHomework'])
                    ->whereNumber('homeworkId');
                Route::put('homework/{homeworkId}', [LearningManagementApiController::class, 'updateHomework'])
                    ->whereNumber('homeworkId');
                Route::get('lesson-plans', [LearningManagementApiController::class, 'lessonPlans']);
                Route::post('lesson-plans', [LearningManagementApiController::class, 'storeLessonPlan']);
                Route::get('lesson-plans/{lessonPlanId}', [LearningManagementApiController::class, 'showLessonPlan'])
                    ->whereNumber('lessonPlanId');
                Route::put('lesson-plans/{lessonPlanId}', [LearningManagementApiController::class, 'updateLessonPlan'])
                    ->whereNumber('lessonPlanId');
                Route::put('lesson-plans/{lessonPlanId}/review', [LearningManagementApiController::class, 'reviewLessonPlan'])
                    ->whereNumber('lessonPlanId');
                Route::get('syllabi', [LearningManagementApiController::class, 'syllabi']);
                Route::post('syllabi', [LearningManagementApiController::class, 'storeSyllabus']);
                Route::get('syllabi/{syllabusId}', [LearningManagementApiController::class, 'showSyllabus'])
                    ->whereNumber('syllabusId');
                Route::put('syllabi/{syllabusId}', [LearningManagementApiController::class, 'updateSyllabus'])
                    ->whereNumber('syllabusId');

                /*
                |--------------------------------------------------------------------------
                | Examinations and marks
                |--------------------------------------------------------------------------
                */
                Route::get('exams', [ExaminationApiController::class, 'index']);
                Route::post('exams', [ExaminationApiController::class, 'store']);
                Route::get('exams/{examId}', [ExaminationApiController::class, 'show'])
                    ->whereNumber('examId');
                Route::put('exams/{examId}', [ExaminationApiController::class, 'update'])
                    ->whereNumber('examId');
                Route::delete('exams/{examId}', [ExaminationApiController::class, 'destroy'])
                    ->whereNumber('examId');
                Route::get('exams/{examId}/marks', [ExaminationApiController::class, 'marks'])
                    ->whereNumber('examId');
                Route::put('exams/{examId}/marks', [ExaminationApiController::class, 'saveMarks'])
                    ->whereNumber('examId');

                /*
                |--------------------------------------------------------------------------
                | Staff directory lookups
                |--------------------------------------------------------------------------
                */
                Route::get('departments', [HrOrganizationApiController::class, 'departments']);
                Route::post('departments', [HrOrganizationApiController::class, 'storeDepartment']);
                Route::get('departments/{departmentId}', [HrOrganizationApiController::class, 'showDepartment'])
                    ->whereNumber('departmentId');
                Route::put('departments/{departmentId}', [HrOrganizationApiController::class, 'updateDepartment'])
                    ->whereNumber('departmentId');
                Route::delete('departments/{departmentId}', [HrOrganizationApiController::class, 'destroyDepartment'])
                    ->whereNumber('departmentId');
                Route::get('designations', [HrOrganizationApiController::class, 'designations']);
                Route::post('designations', [HrOrganizationApiController::class, 'storeDesignation']);
                Route::get('designations/{designationId}', [HrOrganizationApiController::class, 'showDesignation'])
                    ->whereNumber('designationId');
                Route::put('designations/{designationId}', [HrOrganizationApiController::class, 'updateDesignation'])
                    ->whereNumber('designationId');
                Route::delete('designations/{designationId}', [HrOrganizationApiController::class, 'destroyDesignation'])
                    ->whereNumber('designationId');

                /*
                |--------------------------------------------------------------------------
                | HR operations
                |--------------------------------------------------------------------------
                */
                Route::get('leave-types', [HrOperationsApiController::class, 'leaveTypes']);
                Route::post('leave-types', [HrOperationsApiController::class, 'storeLeaveType']);
                Route::put('leave-types/{leaveTypeId}', [HrOperationsApiController::class, 'updateLeaveType'])
                    ->whereNumber('leaveTypeId');
                Route::delete('leave-types/{leaveTypeId}', [HrOperationsApiController::class, 'destroyLeaveType'])
                    ->whereNumber('leaveTypeId');
                Route::get('leaves', [HrOperationsApiController::class, 'leaves']);
                Route::get('leaves/{leaveId}', [HrOperationsApiController::class, 'showLeave'])
                    ->whereNumber('leaveId');
                Route::post('leaves', [HrOperationsApiController::class, 'storeLeave']);
                Route::put('leaves/{leaveId}/approve', [HrOperationsApiController::class, 'approveLeave'])
                    ->whereNumber('leaveId');
                Route::delete('leaves/{leaveId}', [HrOperationsApiController::class, 'cancelLeave'])
                    ->whereNumber('leaveId');
                Route::get('salary-structures', [HrOperationsApiController::class, 'salaryStructures']);
                Route::put('salary-structures/{staffId}', [HrOperationsApiController::class, 'saveSalaryStructure'])
                    ->whereNumber('staffId');
                Route::get('payroll', [HrOperationsApiController::class, 'payrolls']);
                Route::get('payroll/{payrollId}', [HrOperationsApiController::class, 'showPayroll'])
                    ->whereNumber('payrollId');
                Route::post('payroll/generate', [HrOperationsApiController::class, 'generatePayroll']);
                Route::put('payroll/{payrollId}/paid', [HrOperationsApiController::class, 'markPayrollPaid'])
                    ->whereNumber('payrollId');

                /*
                |--------------------------------------------------------------------------
                | Student directory
                |--------------------------------------------------------------------------
                */
                Route::get('students', [StudentDirectoryController::class, 'index']);
                Route::get('students/{studentId}', [StudentDirectoryController::class, 'show'])
                    ->whereNumber('studentId');
                Route::post('students', [StudentDirectoryController::class, 'store']);
                Route::put('students/{studentId}', [StudentDirectoryController::class, 'update'])
                    ->whereNumber('studentId');
                Route::delete('students/{studentId}', [StudentDirectoryController::class, 'destroy'])
                    ->whereNumber('studentId');

                /*
                |--------------------------------------------------------------------------
                | Staff directory
                |--------------------------------------------------------------------------
                */
                Route::get('staff', [StaffDirectoryController::class, 'index']);
                Route::get('staff/{staffId}', [StaffDirectoryController::class, 'show'])
                    ->whereNumber('staffId');
                Route::post('staff', [StaffDirectoryController::class, 'store']);
                Route::put('staff/{staffId}', [StaffDirectoryController::class, 'update'])
                    ->whereNumber('staffId');
                Route::delete('staff/{staffId}', [StaffDirectoryController::class, 'destroy'])
                    ->whereNumber('staffId');

                Route::get('{resource}', [SchoolSetupController::class, 'index'])->whereIn('resource', $schoolSetupResources);
                Route::get('{resource}/{id}', [SchoolSetupController::class, 'show'])->whereIn('resource', $schoolSetupResources)->whereNumber('id');
                Route::post('{resource}', [SchoolSetupController::class, 'store'])
                    ->whereIn('resource', $schoolSetupResources);
                Route::put('{resource}/{id}', [SchoolSetupController::class, 'update'])
                    ->whereIn('resource', $schoolSetupResources)
                    ->whereNumber('id');
                Route::delete('{resource}/{id}', [SchoolSetupController::class, 'destroy'])
                    ->whereIn('resource', $schoolSetupResources)
                    ->whereNumber('id');
            });
    });
});
