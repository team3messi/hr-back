<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Modules\Organization\Http\Controllers\DepartmentController;
use Modules\Organization\Http\Controllers\JobTitleController;

/*
| Organization module: departments and job titles. Mounted under /api/v1 with the `api` middleware group.
*/

Route::middleware(['auth:sanctum', 'account.usable'])->group(function (): void {
    Route::get('departments', [DepartmentController::class, 'index'])->name('departments.index');
    Route::get('departments/tree', [DepartmentController::class, 'tree'])->name('departments.tree');
    Route::post('departments', [DepartmentController::class, 'store'])->name('departments.store');
    Route::get('departments/{department}', [DepartmentController::class, 'show'])->whereUuid('department')->name('departments.show');
    Route::patch('departments/{department}', [DepartmentController::class, 'update'])->whereUuid('department')->name('departments.update');
    Route::post('departments/{department}/deactivate', [DepartmentController::class, 'deactivate'])->whereUuid('department')->name('departments.deactivate');
    Route::post('departments/{department}/activate', [DepartmentController::class, 'activate'])->whereUuid('department')->name('departments.activate');

    Route::get('job-titles', [JobTitleController::class, 'index'])->name('job-titles.index');
    Route::post('job-titles', [JobTitleController::class, 'store'])->name('job-titles.store');
    Route::patch('job-titles/{jobTitle}', [JobTitleController::class, 'update'])->whereUuid('jobTitle')->name('job-titles.update');
    Route::delete('job-titles/{jobTitle}', [JobTitleController::class, 'destroy'])->whereUuid('jobTitle')->name('job-titles.destroy');
});
