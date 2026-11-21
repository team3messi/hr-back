<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Modules\Requests\Http\Controllers\RequestHistoryController;

Route::middleware(['auth:sanctum', 'account.usable'])->group(function (): void {
    Route::get('employees/{employee}/request-history', [RequestHistoryController::class, 'index'])
        ->whereUuid('employee')
        ->name('employees.request-history');
});
