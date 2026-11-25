<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Modules\Attendance\Http\Controllers\AttendanceController;
use Modules\Attendance\Http\Controllers\AttendancePunchController;

// Attendance views (T6) and HR manual punches (T5).
Route::middleware(['auth:sanctum', 'account.usable'])->group(function (): void {
    Route::prefix('employees/{employee}/attendance')->whereUuid('employee')->middleware('visible:employee')->group(function (): void {
        Route::get('/', [AttendanceController::class, 'days'])->name('employees.attendance.days');
        Route::get('punches', [AttendanceController::class, 'punches'])->name('employees.attendance.punches');
        Route::get('monthly', [AttendanceController::class, 'monthly'])->name('employees.attendance.monthly');
    });

    Route::get('attendance/department', [AttendanceController::class, 'department'])->name('attendance.department');
    Route::get('attendance/monthly', [AttendanceController::class, 'departmentMonthly'])->name('attendance.monthly');

    Route::post('attendance/punches', [AttendancePunchController::class, 'store'])->name('attendance.punches.store');
    Route::patch('attendance/punches/{punch}', [AttendancePunchController::class, 'update'])->whereUuid('punch')->name('attendance.punches.update');
    Route::post('attendance/punches/{punch}/void', [AttendancePunchController::class, 'void'])->whereUuid('punch')->name('attendance.punches.void');
});
