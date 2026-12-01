<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Modules\Attendance\Http\Controllers\AttendanceImportController;
use Modules\Attendance\Http\Controllers\QuarantinedPunchController;

// T8: file import (attendance.manage). Linking fingerprint ids to employees is routes/fingerprints.php.
Route::middleware(['auth:sanctum', 'account.usable'])->group(function (): void {
    Route::post('attendance/imports', [AttendanceImportController::class, 'store'])->name('attendance.imports.store');
    Route::get('attendance/imports', [AttendanceImportController::class, 'index'])->name('attendance.imports.index');
    Route::get('attendance/imports/{batch}', [AttendanceImportController::class, 'show'])->whereUuid('batch')->name('attendance.imports.show');

    // Security audit G-04: device punches outside the accepted window, waiting for HR.
    Route::get('attendance/quarantined-punches', [QuarantinedPunchController::class, 'index'])->name('attendance.quarantined-punches.index');
    Route::post('attendance/quarantined-punches/release-batch', [QuarantinedPunchController::class, 'releaseBatch'])->name('attendance.quarantined-punches.release-batch');
    Route::post('attendance/quarantined-punches/{punch}/release', [QuarantinedPunchController::class, 'release'])->whereUuid('punch')->name('attendance.quarantined-punches.release');
    Route::post('attendance/quarantined-punches/{punch}/void', [QuarantinedPunchController::class, 'void'])->whereUuid('punch')->name('attendance.quarantined-punches.void');
});
