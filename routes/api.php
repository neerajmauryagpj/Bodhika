<?php

use App\Http\Controllers\Api\AttendanceApiController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\DashboardController;
use App\Http\Controllers\Api\ExaminationApiController;
use App\Http\Controllers\Api\HrOrganizationApiController;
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
            });

        Route::prefix('parent')
            ->middleware('role:parent')
            ->group(function () {
                Route::get('attendance', [AttendanceApiController::class, 'parentHistory']);
                Route::get('results', [ExaminationApiController::class, 'parentResults']);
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
