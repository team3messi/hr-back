<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Modules\Attendance\Http\Controllers\FingerprintCorrectionController;

// Fingerprint corrections (T7) on the approval engine.
Route::middleware(['auth:sanctum', 'account.usable'])->group(function (): void {
    Route::get('attendance/corrections', [FingerprintCorrectionController::class, 'index'])->name('attendance.corrections.index');
    Route::post('attendance/corrections', [FingerprintCorrectionController::class, 'store'])->name('attendance.corrections.store');
    Route::get('attendance/corrections/{correction}', [FingerprintCorrectionController::class, 'show'])->whereUuid('correction')->name('attendance.corrections.show');
    Route::post('attendance/corrections/{correction}/withdraw', [FingerprintCorrectionController::class, 'withdraw'])->whereUuid('correction')->middleware('visible:correction')->name('attendance.corrections.withdraw');
});
