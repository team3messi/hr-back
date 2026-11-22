<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Modules\Complaints\Http\Controllers\AccusedPickerController;
use Modules\Complaints\Http\Controllers\ComplaintController;
use Modules\Complaints\Http\Controllers\ComplaintDelegationController;
use Modules\Complaints\Providers\Registrars\CoreRegistrar;

// Core complaints (slave1): filing, routing, handling, closing, delegations. Every {id} is a UUID, so the static
// paths of other files (complaints/dashboard, complaints/stats/...) are never captured.
Route::middleware(['auth:sanctum', 'account.usable'])->group(function (): void {
    Route::get('complaints', [ComplaintController::class, 'index'])->name('complaints.index');
    Route::post('complaints', [ComplaintController::class, 'store'])->middleware('throttle:'.CoreRegistrar::FILING_LIMITER)->name('complaints.store');
    Route::post('complaints/level-preview', [ComplaintController::class, 'preview'])->name('complaints.level-preview');
    Route::get('complaints/accused-options', [AccusedPickerController::class, 'index'])->name('complaints.accused-options');

    Route::get('complaints/{complaint}', [ComplaintController::class, 'show'])->whereUuid('complaint')->name('complaints.show');
    Route::post('complaints/{complaint}/raise', [ComplaintController::class, 'raise'])->whereUuid('complaint')->name('complaints.raise');
    Route::post('complaints/{complaint}/forward', [ComplaintController::class, 'forward'])->whereUuid('complaint')->name('complaints.forward');
    Route::post('complaints/{complaint}/take', [ComplaintController::class, 'take'])->whereUuid('complaint')->name('complaints.take');
    Route::post('complaints/{complaint}/assign', [ComplaintController::class, 'assign'])->whereUuid('complaint')->name('complaints.assign');
    Route::post('complaints/{complaint}/close', [ComplaintController::class, 'close'])->whereUuid('complaint')->name('complaints.close');
    Route::post('complaints/{complaint}/disclose', [ComplaintController::class, 'disclose'])->whereUuid('complaint')->name('complaints.disclose');

    Route::get('complaint-delegations', [ComplaintDelegationController::class, 'index'])->name('complaint-delegations.index');
    Route::post('complaint-delegations', [ComplaintDelegationController::class, 'store'])->name('complaint-delegations.store');
    Route::post('complaint-delegations/{delegation}/revoke', [ComplaintDelegationController::class, 'revoke'])->whereUuid('delegation')->name('complaint-delegations.revoke');
});
