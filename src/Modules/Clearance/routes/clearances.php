<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Modules\Clearance\Http\Controllers\ClearanceController;

Route::middleware(['auth:sanctum', 'account.usable'])->group(function (): void {
    Route::get('clearances', [ClearanceController::class, 'index'])->name('clearances.index');
    Route::get('clearances/{clearance}', [ClearanceController::class, 'show'])->whereUuid('clearance')->name('clearances.show');
    Route::post('clearances/{clearance}/items', [ClearanceController::class, 'addItem'])->whereUuid('clearance')->middleware('visible:clearance,clearances.view')->name('clearances.items.store');
    Route::post('clearances/{clearance}/items/{item}/resolve', [ClearanceController::class, 'resolve'])->whereUuid(['clearance', 'item'])->middleware('visible:clearance,clearances.view')->name('clearances.items.resolve');
    Route::post('clearances/{clearance}/certificate', [ClearanceController::class, 'certificate'])->whereUuid('clearance')->middleware('visible:clearance,clearances.view')->name('clearances.certificate');
    Route::post('clearances/{clearance}/certificate/reissue', [ClearanceController::class, 'reissue'])->whereUuid('clearance')->middleware('visible:clearance,clearances.view')->name('clearances.certificate.reissue');
    Route::get('employees/{employee}/clearance', [ClearanceController::class, 'forEmployee'])->whereUuid('employee')->middleware('visible:employee')->name('employees.clearance');
});
