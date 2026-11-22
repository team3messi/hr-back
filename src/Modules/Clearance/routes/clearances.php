<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Modules\Clearance\Http\Controllers\ClearanceController;

Route::middleware(['auth:sanctum', 'account.usable'])->group(function (): void {
    Route::get('clearances', [ClearanceController::class, 'index'])->name('clearances.index');
    Route::get('clearances/{clearance}', [ClearanceController::class, 'show'])->whereUuid('clearance')->name('clearances.show');
    Route::post('clearances/{clearance}/items', [ClearanceController::class, 'addItem'])->whereUuid('clearance')->name('clearances.items.store');
    Route::post('clearances/{clearance}/items/{item}/resolve', [ClearanceController::class, 'resolve'])->whereUuid(['clearance', 'item'])->name('clearances.items.resolve');
    Route::post('clearances/{clearance}/certificate', [ClearanceController::class, 'certificate'])->whereUuid('clearance')->name('clearances.certificate');
    Route::get('employees/{employee}/clearance', [ClearanceController::class, 'forEmployee'])->whereUuid('employee')->name('employees.clearance');
});
