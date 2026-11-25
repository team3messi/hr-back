<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Modules\Memos\Http\Controllers\MemoController;

Route::middleware(['auth:sanctum', 'account.usable'])->group(function (): void {
    Route::get('memos', [MemoController::class, 'index'])->name('memos.index');
    Route::post('memos', [MemoController::class, 'store'])->name('memos.store');
    Route::get('memos/{memo}', [MemoController::class, 'show'])->whereUuid('memo')->name('memos.show');
    Route::post('memos/{memo}/withdraw', [MemoController::class, 'withdraw'])->whereUuid('memo')->middleware('visible:memo')->name('memos.withdraw');

    Route::get('issues', [MemoController::class, 'issues'])->name('issues.index');
    Route::get('issues/{issue}', [MemoController::class, 'showIssue'])->whereUuid('issue')->name('issues.show');
    Route::post('issues/{issue}/status', [MemoController::class, 'issueStatus'])->whereUuid('issue')->middleware('visible:issue,issues.view')->name('issues.status');
});
