<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Modules\Complaints\Http\Controllers\ComplaintAccessLogController;
use Modules\Complaints\Http\Controllers\ComplaintAttachmentController;
use Modules\Complaints\Http\Controllers\ComplaintMessageController;
use Modules\Complaints\Http\Controllers\ComplaintStatsController;

// Phase 5 interaction (worker 4): messages, encrypted attachments, the access log, statistics and dashboard counters.
Route::middleware(['auth:sanctum', 'account.usable'])->group(function (): void {
    Route::get('complaints/dashboard', [ComplaintStatsController::class, 'dashboard'])->name('complaints.dashboard');
    Route::get('complaints/stats/auditor', [ComplaintStatsController::class, 'auditor'])->name('complaints.stats.auditor');
    Route::get('complaint-access-logs', [ComplaintAccessLogController::class, 'index'])->name('complaints.access-logs.index');

    Route::whereUuid(['complaint', 'attachment'])->group(function (): void {
        Route::get('complaints/{complaint}/messages', [ComplaintMessageController::class, 'index'])->name('complaints.messages.index');
        Route::post('complaints/{complaint}/messages', [ComplaintMessageController::class, 'store'])->name('complaints.messages.store');

        Route::get('complaints/{complaint}/attachments', [ComplaintAttachmentController::class, 'index'])->name('complaints.attachments.index');
        Route::post('complaints/{complaint}/attachments', [ComplaintAttachmentController::class, 'store'])->name('complaints.attachments.store');
        Route::get('complaints/{complaint}/attachments/{attachment}/download', [ComplaintAttachmentController::class, 'link'])->name('complaints.attachments.download');

        Route::get('complaints/{complaint}/access-log', [ComplaintAccessLogController::class, 'show'])->name('complaints.access-log');
    });
});

// Signed, 5-minute URL from the download endpoint: no auth header; the signature names the user, whose access is re-checked.
Route::get('complaint-attachments/{attachment}/file', [ComplaintAttachmentController::class, 'file'])
    ->whereUuid('attachment')
    ->middleware('signed')
    ->name('complaints.attachments.file');
