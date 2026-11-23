<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Modules\Custody\Http\Controllers\RoomCountFormController;
use Modules\Shared\Http\Middleware\EnsureSignedRequesterUsable;

// Room counts' form (ROOMS_PLAN §5, worker 4): 5-minute signed links (PDF / Word), re-checked at open.
Route::middleware(['auth:sanctum', 'account.usable'])->group(function (): void {
    Route::get('inventory-counts/{count}/pdf-link', [RoomCountFormController::class, 'pdfLink'])->whereUuid('count')->name('custody.counts.pdf-link');
    Route::get('inventory-counts/{count}/docx-link', [RoomCountFormController::class, 'docxLink'])->whereUuid('count')->name('custody.counts.docx-link');
});

Route::middleware(['signed', EnsureSignedRequesterUsable::class])->get('inventory-counts/{count}/form.{format}', [RoomCountFormController::class, 'file'])
    ->whereUuid('count')->whereIn('format', ['pdf', 'docx'])->name('custody.counts.form-file');
