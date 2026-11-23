<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Modules\Custody\Http\Controllers\RoomCustodyController;

// Room custody (docs/ROOMS_PLAN.md R4, R5; worker 2): registration handovers and splitting by condition.
Route::middleware(['auth:sanctum', 'account.usable'])->group(function (): void {
    Route::post('rooms/{room}/registrations', [RoomCustodyController::class, 'register'])->whereUuid('room')->name('rooms.registrations.store');
    Route::post('custody/{custody}/split', [RoomCustodyController::class, 'split'])->whereUuid('custody')->name('custody.split');
});
