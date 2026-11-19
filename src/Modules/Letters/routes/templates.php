<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Modules\Letters\Http\Controllers\LetterTemplateController;

Route::middleware(['auth:sanctum', 'account.usable'])->group(function (): void {
    Route::get('letter-templates', [LetterTemplateController::class, 'index'])->name('letter-templates.index');
    Route::post('letter-templates', [LetterTemplateController::class, 'store'])->name('letter-templates.store');
    Route::patch('letter-templates/{template}', [LetterTemplateController::class, 'update'])->whereUuid('template')->name('letter-templates.update');
});
