<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Modules\Letters\Http\Controllers\WarningController;

Route::middleware(['auth:sanctum', 'account.usable'])->group(function (): void {
    Route::get('warnings', [WarningController::class, 'index'])->name('warnings.index');
    Route::post('warnings', [WarningController::class, 'store'])->name('warnings.store');

    Route::whereUuid('warning')->group(function (): void {
        Route::get('warnings/{warning}', [WarningController::class, 'show'])->name('warnings.show');
        Route::post('warnings/{warning}/record', [WarningController::class, 'record'])->name('warnings.record');
        Route::post('warnings/{warning}/dismiss', [WarningController::class, 'dismiss'])->name('warnings.dismiss');
        Route::post('warnings/{warning}/respond', [WarningController::class, 'respond'])->name('warnings.respond');
        Route::post('warnings/{warning}/propose', [WarningController::class, 'propose'])->name('warnings.propose');
        Route::post('warnings/{warning}/decide', [WarningController::class, 'decide'])->name('warnings.decide');
        Route::post('warnings/{warning}/inform', [WarningController::class, 'inform'])->name('warnings.inform');
        Route::get('warnings/{warning}/pdf-link', [WarningController::class, 'pdfLink'])->name('warnings.pdf-link');
        Route::post('warnings/{warning}/signed-copy', [WarningController::class, 'signedCopy'])->name('warnings.signed-copy');
    });
});
