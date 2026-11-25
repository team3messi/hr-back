<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Modules\Shared\Http\Middleware\EnsureSignedRequesterUsable;
use Modules\Store\Http\Controllers\HandoverController;
use Modules\Store\Http\Controllers\ItemRequestController;

Route::middleware(['auth:sanctum', 'account.usable'])->group(function (): void {
    Route::get('item-requests', [ItemRequestController::class, 'index'])->name('item-requests.index');
    Route::post('item-requests', [ItemRequestController::class, 'store'])->name('item-requests.store');
    Route::prefix('item-requests/{itemRequest}')->whereUuid('itemRequest')->middleware('visible:itemRequest')->group(function (): void {
        Route::get('/', [ItemRequestController::class, 'show'])->name('item-requests.show');
        Route::post('withdraw', [ItemRequestController::class, 'withdraw'])->name('item-requests.withdraw');
        Route::patch('lines', [ItemRequestController::class, 'lower'])->name('item-requests.lines');
        Route::post('close', [ItemRequestController::class, 'close'])->name('item-requests.close');
        Route::post('handovers', [ItemRequestController::class, 'handover'])->name('item-requests.handovers');
    });

    Route::get('handovers', [HandoverController::class, 'index'])->name('handovers.index');
    Route::post('handovers', [HandoverController::class, 'store'])->name('handovers.store');
    Route::prefix('handovers/{handover}')->whereUuid('handover')->middleware('visible:handover')->group(function (): void {
        Route::get('/', [HandoverController::class, 'show'])->name('handovers.show');
        Route::post('acknowledge', [HandoverController::class, 'acknowledge'])->name('handovers.acknowledge');
        Route::post('attachments', [HandoverController::class, 'attach'])->name('handovers.attachments');
        Route::get('print', [HandoverController::class, 'print'])->name('handovers.print');
        Route::get('print-link', [HandoverController::class, 'printLink'])->name('handovers.print-link');
    });
});

// A3: the printable record through a 5-minute signed link (a new browser tab has no token); re-checked at open.
Route::middleware(['signed', EnsureSignedRequesterUsable::class])->get('handovers/{handover}/print-file', [HandoverController::class, 'printFile'])
    ->whereUuid('handover')->name('handovers.print-file');
