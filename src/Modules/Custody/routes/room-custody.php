<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Modules\Custody\Http\Controllers\RoomCustodyController;

// Room custody (RM-R4, RM-R5): registration handovers and splitting by condition.
Route::middleware(['auth:sanctum', 'account.usable'])->group(function (): void {
    Route::post('rooms/{room}/registrations', [RoomCustodyController::class, 'register'])->whereUuid('room')->name('rooms.registrations.store');
    // V54: custody an employee already holds.
    Route::post('employees/{employee}/custody/registrations', [RoomCustodyController::class, 'registerForEmployee'])->whereUuid('employee')->middleware('visible:employee')->name('employees.custody.registrations.store');
    Route::post('custody/{custody}/split', [RoomCustodyController::class, 'split'])->whereUuid('custody')->middleware('visible:custody,custody.view-record')->name('custody.split');
});
