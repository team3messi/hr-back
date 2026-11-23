<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Modules\Recruitment\Http\Controllers\CandidateController;
use Modules\Shared\Http\Middleware\EnsureSignedRequesterUsable;

// Recruitment (Phase 11 group 3, worker 4).
Route::middleware(['auth:sanctum', 'account.usable'])->group(function (): void {
    Route::get('candidates', [CandidateController::class, 'index'])->name('recruitment.candidates.index');
    Route::post('candidates', [CandidateController::class, 'store'])->name('recruitment.candidates.store');
    Route::get('candidates/{candidate}', [CandidateController::class, 'show'])->whereUuid('candidate')->name('recruitment.candidates.show');
    Route::patch('candidates/{candidate}', [CandidateController::class, 'update'])->whereUuid('candidate')->name('recruitment.candidates.update');
    Route::post('candidates/{candidate}/stage', [CandidateController::class, 'stage'])->whereUuid('candidate')->name('recruitment.candidates.stage');
    Route::get('candidates/{candidate}/notes', [CandidateController::class, 'notes'])->whereUuid('candidate')->name('recruitment.candidates.notes');
    Route::post('candidates/{candidate}/notes', [CandidateController::class, 'addNote'])->whereUuid('candidate')->name('recruitment.candidates.notes.store');
    Route::post('candidates/{candidate}/cv', [CandidateController::class, 'uploadCv'])->whereUuid('candidate')->name('recruitment.candidates.cv');
    Route::get('candidates/{candidate}/cv-link', [CandidateController::class, 'cvLink'])->whereUuid('candidate')->name('recruitment.candidates.cv-link');
    Route::post('candidates/{candidate}/convert', [CandidateController::class, 'convert'])->whereUuid('candidate')->name('recruitment.candidates.convert');
});

// R4: the CV through a 5-minute signed link (a new tab has no token); re-checked at open.
Route::middleware(['signed', EnsureSignedRequesterUsable::class])->get('candidates/{candidate}/cv-file', [CandidateController::class, 'cvFile'])
    ->whereUuid('candidate')->name('recruitment.candidates.cv-file');
