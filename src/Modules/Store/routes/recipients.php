<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Modules\Store\Http\Controllers\StoreRecipientController;

// V25: the storekeeper's recipient picker (handovers and custody transfers).
Route::middleware(['auth:sanctum', 'account.usable', 'throttle:60,1'])->group(function (): void {
    Route::get('store/recipients', [StoreRecipientController::class, 'index'])->name('store.recipients.index');
});
