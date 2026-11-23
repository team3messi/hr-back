<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Modules\Custody\Http\Controllers\RoomController;

// Rooms (docs/ROOMS_PLAN.md S1, worker 3). Room custody (registrations, split) lives in room-custody.php.
Route::middleware(['auth:sanctum', 'account.usable'])->group(function (): void {
    Route::get('rooms', [RoomController::class, 'index'])->name('rooms.index');
    Route::post('rooms', [RoomController::class, 'store'])->name('rooms.store');
    Route::get('rooms/{room}', [RoomController::class, 'show'])->whereUuid('room')->name('rooms.show');
    Route::patch('rooms/{room}', [RoomController::class, 'update'])->whereUuid('room')->name('rooms.update');
    Route::get('rooms/{room}/custody', [RoomController::class, 'custody'])->whereUuid('room')->name('rooms.custody');
});
