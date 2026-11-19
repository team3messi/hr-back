<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Modules\Attendance\Http\Controllers\AttendanceImportController;
use Modules\Attendance\Http\Controllers\UnmatchedPunchController;

// T8: file import and unmatched punches (attendance.manage).
Route::middleware(['auth:sanctum', 'account.usable'])->group(function (): void {
    Route::post('attendance/imports', [AttendanceImportController::class, 'store'])->name('attendance.imports.store');
    Route::get('attendance/imports', [AttendanceImportController::class, 'index'])->name('attendance.imports.index');
    Route::get('attendance/imports/{batch}', [AttendanceImportController::class, 'show'])->whereUuid('batch')->name('attendance.imports.show');

    Route::get('attendance/unmatched-punches', [UnmatchedPunchController::class, 'index'])->name('attendance.unmatched-punches.index');
    Route::post('attendance/unmatched-punches/link', [UnmatchedPunchController::class, 'link'])->name('attendance.unmatched-punches.link');
});
