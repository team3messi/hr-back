<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Modules\Requests\Http\Controllers\AdministrativeNeedController;
use Modules\Requests\Http\Controllers\AttachmentController;
use Modules\Requests\Http\Controllers\FaultReportController;
use Modules\Shared\Http\Middleware\EnsureSignedRequesterUsable;

Route::middleware(['auth:sanctum', 'account.usable'])->group(function (): void {
    Route::get('fault-reports', [FaultReportController::class, 'index'])->name('fault-reports.index');
    Route::post('fault-reports', [FaultReportController::class, 'store'])->name('fault-reports.store');
    Route::get('fault-reports/{faultReport}', [FaultReportController::class, 'show'])->name('fault-reports.show');
    Route::post('fault-reports/{faultReport}/status', [FaultReportController::class, 'changeStatus'])->middleware('visible:faultReport')->name('fault-reports.status');

    Route::get('administrative-needs', [AdministrativeNeedController::class, 'index'])->name('administrative-needs.index');
    Route::post('administrative-needs', [AdministrativeNeedController::class, 'store'])->name('administrative-needs.store');
    Route::get('administrative-needs/{administrativeNeed}', [AdministrativeNeedController::class, 'show'])->whereUuid('administrativeNeed')->name('administrative-needs.show');
    Route::post('administrative-needs/{administrativeNeed}/withdraw', [AdministrativeNeedController::class, 'withdraw'])->whereUuid('administrativeNeed')->middleware('visible:administrativeNeed')->name('administrative-needs.withdraw');

    Route::get('attachments/{attachment}/download', [AttachmentController::class, 'downloadLink'])->name('attachments.download');
});

// Signed, short-lived URL from attachments/{id}/download: no auth header, the signature is the access check.
Route::get('attachments/{attachment}/file', [AttachmentController::class, 'file'])
    ->middleware(['signed', EnsureSignedRequesterUsable::class.':by,404'])
    ->name('attachments.file');

require __DIR__.'/routes/request-history.php';
