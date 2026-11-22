<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Modules\Letters\Http\Controllers\LetterPdfController;
use Modules\Letters\Http\Controllers\ThankYouLetterController;
use Modules\Shared\Http\Middleware\EnsureSignedRequesterUsable;

Route::middleware(['auth:sanctum', 'account.usable'])->group(function (): void {
    Route::get('thank-you-letters', [ThankYouLetterController::class, 'index'])->name('thank-you-letters.index');
    Route::post('thank-you-letters', [ThankYouLetterController::class, 'store'])->name('thank-you-letters.store');

    Route::whereUuid('letter')->group(function (): void {
        Route::get('thank-you-letters/{letter}', [ThankYouLetterController::class, 'show'])->name('thank-you-letters.show');
        Route::patch('thank-you-letters/{letter}', [ThankYouLetterController::class, 'update'])->name('thank-you-letters.update');
        Route::post('thank-you-letters/{letter}/cancel', [ThankYouLetterController::class, 'cancel'])->name('thank-you-letters.cancel');
        Route::post('thank-you-letters/{letter}/approve', [ThankYouLetterController::class, 'approve'])->name('thank-you-letters.approve');
        Route::post('thank-you-letters/{letter}/acknowledge', [ThankYouLetterController::class, 'acknowledge'])->name('thank-you-letters.acknowledge');
        Route::get('thank-you-letters/{letter}/pdf-link', [ThankYouLetterController::class, 'pdfLink'])->name('thank-you-letters.pdf-link');
        Route::post('thank-you-letters/{letter}/signed-copy', [ThankYouLetterController::class, 'signedCopy'])->name('thank-you-letters.signed-copy');
    });
});

// Signed, 5-minute URL from a pdf-link endpoint (thank-you | warning).
Route::get('letters/{type}/{id}/pdf', [LetterPdfController::class, 'file'])
    ->whereIn('type', ['thank-you', 'warning'])
    ->whereUuid('id')
    ->middleware(['signed', EnsureSignedRequesterUsable::class.':by,404'])
    ->name('letters.pdf');
