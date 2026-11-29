<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Modules\Dashboard\Http\Controllers\DashboardController;
use Modules\Dashboard\Http\Controllers\MyHomeController;

/*
| Dashboard (F1). Mounted under /api/v1 with the `api` middleware group.
*/

Route::middleware(['auth:sanctum', 'account.usable'])->group(function (): void {
    Route::get('dashboard', DashboardController::class)->name('dashboard.show');
    // V45: the employee's own home in one call.
    Route::get('me/home', MyHomeController::class)->name('me.home');
});
