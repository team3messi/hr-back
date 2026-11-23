<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Modules\Shared\Http\Middleware\EnsureSignedRequesterUsable;
use Modules\Training\Http\Controllers\TrainingCertificateFileController;
use Modules\Training\Http\Controllers\TrainingController;

/*
| Training (PHASE_11_PLAN §0.5 T1–T8). Mounted under /api/v1 with the `api` middleware group.
*/

Route::middleware(['auth:sanctum', 'account.usable'])->group(function (): void {
    Route::get('trainings', [TrainingController::class, 'index'])->name('trainings.index');
    Route::post('trainings', [TrainingController::class, 'store'])->name('trainings.store');

    Route::whereUuid('training')->group(function (): void {
        Route::get('trainings/{training}', [TrainingController::class, 'show'])->name('trainings.show');
        Route::post('trainings/{training}/approve', [TrainingController::class, 'approve'])->name('trainings.approve');
        Route::post('trainings/{training}/reject', [TrainingController::class, 'reject'])->name('trainings.reject');
        Route::post('trainings/{training}/withdraw', [TrainingController::class, 'withdraw'])->name('trainings.withdraw');
        Route::get('trainings/{training}/certificate-link', [TrainingController::class, 'certificateLink'])->name('trainings.certificate-link');
    });
});

// The 5-minute signed certificate link (no token; issued by certificate-link above, re-checked at open).
Route::get('trainings/{training}/certificate', TrainingCertificateFileController::class)
    ->whereUuid('training')
    ->middleware(['signed', EnsureSignedRequesterUsable::class.':by,404'])
    ->name('trainings.certificate.file');
