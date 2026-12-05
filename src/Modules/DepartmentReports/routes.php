<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Modules\DepartmentReports\Http\Controllers\DepartmentReportController;

Route::middleware(['auth:sanctum', 'account.usable'])->group(function (): void {
    Route::get('department-reports', [DepartmentReportController::class, 'index'])->name('department-reports.index');
    Route::get('period-reports/teams', [DepartmentReportController::class, 'periodTeams'])->name('period-reports.teams'); // V57
    Route::get('period-reports', [DepartmentReportController::class, 'period'])->middleware('throttle:60,1')->name('period-reports.show'); // V57
    Route::prefix('department-reports/{report}')->whereUuid('report')->group(function (): void {
        Route::get('/', [DepartmentReportController::class, 'show'])->name('department-reports.show');
        Route::patch('/', [DepartmentReportController::class, 'update'])->name('department-reports.update');
        Route::post('refresh', [DepartmentReportController::class, 'refresh'])->name('department-reports.refresh');
        Route::post('submit', [DepartmentReportController::class, 'submit'])->name('department-reports.submit');
    });

    Route::get('performance/cycles', [DepartmentReportController::class, 'cycles'])->name('performance.cycles.index');
    Route::get('performance/cycles/{cycle}', [DepartmentReportController::class, 'cycle'])->whereUuid('cycle')->name('performance.cycles.show');
});
