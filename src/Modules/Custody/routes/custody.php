<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Modules\Custody\Http\Controllers\CustodyController;
use Modules\Custody\Http\Controllers\CustodyRecordController;
use Modules\Custody\Http\Controllers\InventoryCountController;
use Modules\Custody\Policies\CustodyPolicy;

// Custody and inventory counts.
Route::middleware(['auth:sanctum', 'account.usable'])->group(function (): void {
    Route::get('employees/{employee}/custody', [CustodyController::class, 'employee'])->whereUuid('employee')->middleware('visible:employee,view|'.CustodyPolicy::VIEW_EMPLOYEE)->name('custody.employee');
    Route::get('employees/{employee}/termination-checks', [CustodyController::class, 'terminationChecks'])->whereUuid('employee')->middleware('visible:employee,view|'.CustodyPolicy::TERMINATION_CHECKS)->name('custody.termination-checks');
    Route::get('departments/{department}/custody', [CustodyController::class, 'department'])->whereUuid('department')->name('custody.department');

    Route::get('custody', [CustodyRecordController::class, 'index'])->name('custody.index');
    Route::get('custody/{custody}', [CustodyRecordController::class, 'show'])->whereUuid('custody')->name('custody.show');
    Route::get('custody-returns', [CustodyRecordController::class, 'returns'])->name('custody.returns.index');
    Route::post('custody/{custody}/return', [CustodyController::class, 'return'])->whereUuid('custody')->middleware('visible:custody,custody.view-record')->name('custody.return');
    Route::post('custody/{custody}/write-off', [CustodyController::class, 'writeOff'])->whereUuid('custody')->middleware('visible:custody,custody.view-record')->name('custody.write-off');
    Route::post('custody/{custody}/transfer', [CustodyController::class, 'transfer'])->whereUuid('custody')->middleware('visible:custody,custody.view-record')->name('custody.transfer');
    Route::post('custody-returns/{return}/decision', [CustodyController::class, 'decide'])->whereUuid('return')->name('custody.returns.decide');

    Route::get('inventory-schedules', [InventoryCountController::class, 'schedules'])->name('custody.schedules.index');
    Route::post('inventory-schedules', [InventoryCountController::class, 'storeSchedule'])->name('custody.schedules.store');
    Route::patch('inventory-schedules/{schedule}', [InventoryCountController::class, 'updateSchedule'])->whereUuid('schedule')->name('custody.schedules.update');
    Route::get('inventory-counts', [InventoryCountController::class, 'index'])->name('custody.counts.index');
    Route::post('inventory-counts', [InventoryCountController::class, 'store'])->name('custody.counts.store');
    Route::get('inventory-counts/{count}', [InventoryCountController::class, 'show'])->whereUuid('count')->name('custody.counts.show');
    Route::put('inventory-counts/{count}/lines', [InventoryCountController::class, 'saveLines'])->whereUuid('count')->name('custody.counts.lines');
    Route::post('inventory-counts/{count}/import', [InventoryCountController::class, 'import'])->whereUuid('count')->name('custody.counts.import');
    Route::get('inventory-counts/{count}/files/{file}', [InventoryCountController::class, 'file'])->whereUuid(['count', 'file'])->name('custody.counts.file');
    Route::post('inventory-counts/{count}/submit', [InventoryCountController::class, 'submit'])->whereUuid('count')->name('custody.counts.submit');
    Route::post('inventory-counts/{count}/review', [InventoryCountController::class, 'review'])->whereUuid('count')->name('custody.counts.review');
});
