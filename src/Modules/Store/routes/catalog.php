<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Modules\Store\Http\Controllers\CatalogController;
use Modules\Store\Http\Controllers\StockController;

Route::middleware(['auth:sanctum', 'account.usable'])->prefix('store')->group(function (): void {
    Route::get('categories', [CatalogController::class, 'categories'])->name('store.categories.index');
    Route::post('categories', [CatalogController::class, 'storeCategory'])->name('store.categories.store');
    Route::patch('categories/{category}', [CatalogController::class, 'updateCategory'])->whereUuid('category')->name('store.categories.update');

    Route::get('items', [CatalogController::class, 'items'])->name('store.items.index');
    Route::post('items', [CatalogController::class, 'storeItem'])->name('store.items.store');
    Route::get('items/{item}', [CatalogController::class, 'item'])->whereUuid('item')->name('store.items.show');
    Route::patch('items/{item}', [CatalogController::class, 'updateItem'])->whereUuid('item')->name('store.items.update');
    Route::get('items/{item}/units', [CatalogController::class, 'units'])->whereUuid('item')->name('store.items.units');
    Route::get('items/{item}/movements', [CatalogController::class, 'movements'])->whereUuid('item')->name('store.items.movements');

    Route::post('receipts', [StockController::class, 'receipt'])->name('store.receipts.store');
    Route::post('adjustments', [StockController::class, 'adjustment'])->name('store.adjustments.store');
    Route::post('write-offs', [StockController::class, 'writeOff'])->name('store.write-offs.store');
});
