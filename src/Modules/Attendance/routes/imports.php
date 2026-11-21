<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Modules\Attendance\Http\Controllers\AttendanceImportController;
use Modules\Attendance\Http\Controllers\QuarantinedPunchController;
use Modules\Attendance\Http\Controllers\UnmatchedPunchController;

// T8: file import and unmatched punches (attendance.manage).
Route::middleware(['auth:sanctum', 'account.usable'])->group(function (): void {
    Route::post('attendance/imports', [AttendanceImportController::class, 'store'])->name('attendance.imports.store');
    Route::get('attendance/imports', [AttendanceImportController::class, 'index'])->name('attendance.imports.index');
    Route::get('attendance/imports/{batch}', [AttendanceImportController::class, 'show'])->whereUuid('batch')->name('attendance.imports.show');

    Route::get('attendance/unmatched-punches', [UnmatchedPunchController::class, 'index'])->name('attendance.unmatched-punches.index');
    Route::post('attendance/unmatched-punches/link', [UnmatchedPunchController::class, 'link'])->name('attendance.unmatched-punches.link');

    // Security audit G-04: device punches outside the accepted window, waiting for HR.
    Route::get('attendance/quarantined-punches', [QuarantinedPunchController::class, 'index'])->name('attendance.quarantined-punches.index');
    Route::post('attendance/quarantined-punches/release-batch', [QuarantinedPunchController::class, 'releaseBatch'])->name('attendance.quarantined-punches.release-batch');
    Route::post('attendance/quarantined-punches/{punch}/release', [QuarantinedPunchController::class, 'release'])->whereUuid('punch')->name('attendance.quarantined-punches.release');
    Route::post('attendance/quarantined-punches/{punch}/void', [QuarantinedPunchController::class, 'void'])->whereUuid('punch')->name('attendance.quarantined-punches.void');
});
