<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Modules\Custody\Http\Controllers\ImportDisputeController;

// Disputes of custody imported from the store workbook (STORE_IMPORT_PLAN D3 / D4, worker 3).
Route::middleware(['auth:sanctum', 'account.usable'])->group(function (): void {
    Route::get('custody/import-disputes', [ImportDisputeController::class, 'index'])->name('custody.import-disputes.index');
    Route::post('custody/import-disputes', [ImportDisputeController::class, 'store'])->name('custody.import-disputes.store');
    Route::get('custody/import-disputes/{importDispute}', [ImportDisputeController::class, 'show'])->whereUuid('importDispute')->name('custody.import-disputes.show');
    Route::post('custody/import-disputes/{importDispute}/reject', [ImportDisputeController::class, 'reject'])->whereUuid('importDispute')->name('custody.import-disputes.reject');
    Route::post('custody/import-disputes/{importDispute}/uphold', [ImportDisputeController::class, 'uphold'])->whereUuid('importDispute')->name('custody.import-disputes.uphold');
});
