<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Modules\Store\Http\Controllers\StoreImportConfirmController;
use Modules\Store\Http\Controllers\StoreImportController;
use Modules\Store\Http\Controllers\StoreImportTemplateController;

// The store-workbook import (docs/STORE_IMPORT_PLAN.md §3). Upload / preview / choices: slave1; confirm: slave2.
Route::middleware(['auth:sanctum', 'account.usable'])->prefix('store')->group(function (): void {
    Route::get('imports/template', StoreImportTemplateController::class)->name('store.imports.template');
    Route::post('imports', [StoreImportController::class, 'store'])->name('store.imports.store');
    Route::get('imports/{import}', [StoreImportController::class, 'show'])->whereUuid('import')->name('store.imports.show');
    Route::patch('imports/{import}/choices', [StoreImportController::class, 'choices'])->whereUuid('import')->name('store.imports.choices');
    Route::post('imports/{import}/confirm', StoreImportConfirmController::class)->whereUuid('import')->name('store.imports.confirm');
});
