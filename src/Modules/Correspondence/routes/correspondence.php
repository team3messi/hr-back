<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Modules\Correspondence\Http\Controllers\CorrespondenceAttachmentController;
use Modules\Correspondence\Http\Controllers\CorrespondenceController;
use Modules\Shared\Http\Middleware\EnsureSignedRequesterUsable;

// Incoming and outgoing correspondence (PHASE_11_PLAN §0.5 CO1–CO7, worker 3). Never deleted: no DELETE route.
Route::middleware(['auth:sanctum', 'account.usable'])->group(function (): void {
    Route::get('correspondence', [CorrespondenceController::class, 'index'])->name('correspondence.index');
    Route::post('correspondence', [CorrespondenceController::class, 'store'])->name('correspondence.store');
    Route::get('correspondence/{correspondence}', [CorrespondenceController::class, 'show'])->whereUuid('correspondence')->name('correspondence.show');
    Route::patch('correspondence/{correspondence}', [CorrespondenceController::class, 'update'])->whereUuid('correspondence')->name('correspondence.update');
    Route::post('correspondence/{correspondence}/assign', [CorrespondenceController::class, 'assign'])->whereUuid('correspondence')->name('correspondence.assign');
    Route::post('correspondence/{correspondence}/unassign', [CorrespondenceController::class, 'unassign'])->whereUuid('correspondence')->name('correspondence.unassign');
    Route::post('correspondence/{correspondence}/status', [CorrespondenceController::class, 'status'])->whereUuid('correspondence')->name('correspondence.status');
    Route::post('correspondence/{correspondence}/comments', [CorrespondenceController::class, 'comment'])->whereUuid('correspondence')->name('correspondence.comments.store');
    Route::post('correspondence/{correspondence}/attachments', [CorrespondenceAttachmentController::class, 'store'])->whereUuid('correspondence')->name('correspondence.attachments.store');
    Route::get('correspondence/{correspondence}/attachments/{attachment}/link', [CorrespondenceAttachmentController::class, 'link'])
        ->whereUuid(['correspondence', 'attachment'])->name('correspondence.attachments.link');
});

// Signed, short-lived URL from …/attachments/{a}/link: no auth header; the signature and a fresh access check decide.
Route::get('correspondence-attachments/{attachment}/file', [CorrespondenceAttachmentController::class, 'file'])
    ->whereUuid('attachment')
    ->middleware(['signed', EnsureSignedRequesterUsable::class.':by,404'])
    ->name('correspondence.attachments.file');
