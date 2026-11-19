<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Modules\Circulars\Http\Controllers\CircularController;

Route::middleware(['auth:sanctum', 'account.usable'])->group(function (): void {
    Route::get('circulars', [CircularController::class, 'index'])->name('circulars.index');
    Route::post('circulars', [CircularController::class, 'store'])->name('circulars.store');
    Route::prefix('circulars/{circular}')->whereUuid('circular')->group(function (): void {
        Route::get('/', [CircularController::class, 'show'])->name('circulars.show');
        Route::post('acknowledge', [CircularController::class, 'acknowledge'])->name('circulars.acknowledge');
        Route::post('withdraw', [CircularController::class, 'withdraw'])->name('circulars.withdraw');
        Route::get('recipients', [CircularController::class, 'recipients'])->name('circulars.recipients');
    });
});
