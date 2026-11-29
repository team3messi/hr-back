<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Modules\Performance\Http\Controllers\EvaluationController;
use Modules\Performance\Http\Controllers\PerformanceController;
use Modules\Performance\Http\Controllers\PerformanceFlagController;

// Performance: criteria, monthly evaluations, year-end summary, consistency report.
Route::middleware(['auth:sanctum', 'account.usable'])->group(function (): void {
    Route::get('evaluation-criteria', [PerformanceController::class, 'criteria'])->name('evaluation-criteria.index');
    Route::post('evaluation-criteria', [PerformanceController::class, 'storeCriterion'])->name('evaluation-criteria.store');
    Route::patch('evaluation-criteria/{criterion}', [PerformanceController::class, 'updateCriterion'])->whereUuid('criterion')->name('evaluation-criteria.update');

    Route::get('evaluations', [EvaluationController::class, 'index'])->name('evaluations.index');

    Route::whereUuid('evaluation')->group(function (): void {
        Route::get('evaluations/{evaluation}', [EvaluationController::class, 'show'])->name('evaluations.show');
        Route::put('evaluations/{evaluation}/scores', [EvaluationController::class, 'scores'])->name('evaluations.scores');
        Route::post('evaluations/{evaluation}/submit', [EvaluationController::class, 'submit'])->name('evaluations.submit');
        Route::post('evaluations/{evaluation}/exclude', [EvaluationController::class, 'exclude'])->name('evaluations.exclude');
        Route::post('evaluations/{evaluation}/reopen', [EvaluationController::class, 'reopen'])->name('evaluations.reopen');
        Route::post('evaluations/{evaluation}/reassign', [EvaluationController::class, 'reassign'])->name('evaluations.reassign');
        Route::post('evaluations/{evaluation}/acknowledge', [EvaluationController::class, 'acknowledge'])->name('evaluations.acknowledge');
        Route::post('evaluations/{evaluation}/comment', [EvaluationController::class, 'comment'])->name('evaluations.comment');
        Route::post('evaluations/{evaluation}/hr-response', [EvaluationController::class, 'respond'])->name('evaluations.hr-response');
    });

    // V41: add a form outside the monthly opening (outside your scope → 404).
    Route::post('employees/{employee}/evaluations', [EvaluationController::class, 'store'])->whereUuid('employee')->middleware('visible:employee')->name('employees.evaluations.store');
    Route::get('employees/{employee}/evaluations/summary', [PerformanceController::class, 'yearSummary'])->whereUuid('employee')->middleware('visible:employee')->name('employees.evaluations.summary');
    // V46: employees with a performance indicator (<= 7 out of 10, repeated two months in a row).
    Route::get('performance/flags', [PerformanceFlagController::class, 'index'])->name('performance.flags');
    Route::get('performance/consistency', [PerformanceController::class, 'consistency'])->name('performance.consistency');
});
