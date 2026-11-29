<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Modules\Shared\Http\Controllers\AuditLogController;
use Modules\Shared\Http\Controllers\LabelsController;
use Modules\Shared\Http\Controllers\PageViewController;
use Modules\Shared\Http\Controllers\SettingsController;

Route::middleware(['auth:sanctum', 'account.usable'])->group(function (): void {
    Route::get('settings', [SettingsController::class, 'show'])->name('settings.show');
    Route::patch('settings', [SettingsController::class, 'update'])->name('settings.update');

    Route::get('audit-logs', [AuditLogController::class, 'index'])->name('audit-logs.index');
    Route::post('page-views', [PageViewController::class, 'store'])->middleware('throttle:240,1')->name('page-views.store');

    // V32: the labels dictionary (every code's phrase, request language).
    Route::get('labels', [LabelsController::class, 'index'])->name('labels.index');
});
