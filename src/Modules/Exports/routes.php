<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Modules\Exports\Http\Controllers\ExportController;
use Modules\Shared\Http\Middleware\EnsureSignedRequesterUsable;

/*
| Exports (Phase 10, PHASE_10_PLAN §6 / §6b). Mounted under /api/v1 with the `api` middleware group.
*/

Route::middleware(['auth:sanctum', 'account.usable'])->group(function (): void {
    Route::get('exports/catalog', [ExportController::class, 'catalog'])->name('exports.catalog');
    Route::get('exports', [ExportController::class, 'index'])->name('exports.index');
    Route::post('exports', [ExportController::class, 'store'])->name('exports.store');

    Route::whereUuid('export')->group(function (): void {
        Route::get('exports/{export}', [ExportController::class, 'show'])->name('exports.show');
        Route::get('exports/{export}/download-link', [ExportController::class, 'downloadLink'])->name('exports.download-link');
    });
});

// Signed-URL target (no token; issued by download-link, valid 5 minutes, `by` = the requester).
Route::middleware('signed')->group(function (): void {
    Route::get('exports/{export}/file', [ExportController::class, 'file'])->whereUuid('export')->middleware(EnsureSignedRequesterUsable::class)->name('exports.file');
});
