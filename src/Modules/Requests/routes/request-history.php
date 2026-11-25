<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Modules\Requests\Http\Controllers\RequestHistoryController;
use Modules\Requests\Http\Controllers\RequestsFeedController;

Route::middleware(['auth:sanctum', 'account.usable'])->group(function (): void {
    Route::get('employees/{employee}/request-history', [RequestHistoryController::class, 'index'])
        ->whereUuid('employee')
        ->middleware('visible:employee')
        ->name('employees.request-history');

    // F2: the unified requests feed.
    Route::get('requests/feed', [RequestsFeedController::class, 'index'])->name('requests.feed');
});
