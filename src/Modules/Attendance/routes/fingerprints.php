<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Modules\Attendance\Http\Controllers\FingerprintController;

// Fingerprint IDs (the employee's number on the device) ↔ employees, and raw punches (attendance.manage).
Route::middleware(['auth:sanctum', 'account.usable'])->group(function (): void {
    Route::get('attendance/fingerprints', [FingerprintController::class, 'index'])->name('attendance.fingerprints.index');
    Route::put('attendance/fingerprints/{fingerprintId}', [FingerprintController::class, 'update'])
        ->where('fingerprintId', '[^/]{1,64}')->name('attendance.fingerprints.update');
    Route::get('attendance/logs', [FingerprintController::class, 'logs'])->name('attendance.logs.index');
});
