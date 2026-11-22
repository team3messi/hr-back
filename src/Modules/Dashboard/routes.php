<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Modules\Dashboard\Http\Controllers\DashboardController;

/*
| Dashboard (Phase 11 §2, F1). Mounted under /api/v1 with the `api` middleware group.
*/

Route::middleware(['auth:sanctum', 'account.usable'])->group(function (): void {
    Route::get('dashboard', DashboardController::class)->name('dashboard.show');
});
