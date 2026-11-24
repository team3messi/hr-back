<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Modules\HrImports\Http\Controllers\HrImportController;

// HR go-live imports (owner 2026-11-24): employees, opening balances, contracts. {kind} has no route constraint, so an
// unauthenticated call always answers 401; an unknown kind is a 404 after authentication and the permission check.
Route::middleware(['auth:sanctum', 'account.usable'])->prefix('hr-imports')->group(function (): void {
    Route::get('{kind}/template', [HrImportController::class, 'template'])->name('hr-imports.template');
    Route::post('{kind}', [HrImportController::class, 'store'])->name('hr-imports.store');
    Route::get('{import}', [HrImportController::class, 'show'])->whereUuid('import')->name('hr-imports.show');
    Route::patch('{import}/choices', [HrImportController::class, 'choices'])->whereUuid('import')->name('hr-imports.choices');
    Route::post('{import}/confirm', [HrImportController::class, 'confirm'])->whereUuid('import')->name('hr-imports.confirm');
});
