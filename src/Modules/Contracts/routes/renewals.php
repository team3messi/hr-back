<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Modules\Contracts\Http\Controllers\RenewalController;

Route::middleware(['auth:sanctum', 'account.usable'])->group(function (): void {
    Route::get('contract-renewals', [RenewalController::class, 'index'])->name('contract-renewals.index');
    Route::prefix('contract-renewals/{renewal}')->whereUuid('renewal')->group(function (): void {
        Route::get('/', [RenewalController::class, 'show'])->name('contract-renewals.show');
        Route::post('recommend', [RenewalController::class, 'recommend'])->name('contract-renewals.recommend');
        Route::post('decide', [RenewalController::class, 'decide'])->name('contract-renewals.decide');
        Route::post('inform', [RenewalController::class, 'inform'])->name('contract-renewals.inform');
    });
});
