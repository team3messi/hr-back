<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Modules\Employees\Http\Controllers\ContractController;
use Modules\Employees\Http\Controllers\EmployeeController;
use Modules\Employees\Http\Controllers\SignedFileController;

/*
| Employees module: profiles, job history, photos and contracts. Mounted under /api/v1 with the `api` middleware group.
*/

Route::middleware(['auth:sanctum', 'account.usable'])->group(function (): void {
    Route::get('me/profile', [EmployeeController::class, 'me'])->name('me.profile');

    Route::get('employees', [EmployeeController::class, 'index'])->name('employees.index');
    Route::post('employees', [EmployeeController::class, 'store'])->name('employees.store');

    Route::whereUuid('employee')->group(function (): void {
        Route::get('employees/{employee}', [EmployeeController::class, 'show'])->name('employees.show');
        Route::patch('employees/{employee}', [EmployeeController::class, 'update'])->name('employees.update');
        Route::post('employees/{employee}/terminate', [EmployeeController::class, 'terminate'])->name('employees.terminate');
        Route::post('employees/{employee}/photo', [EmployeeController::class, 'uploadPhoto'])->name('employees.photo.upload');
        Route::get('employees/{employee}/photo', [EmployeeController::class, 'photo'])->name('employees.photo');
        Route::get('employees/{employee}/job-history', [EmployeeController::class, 'jobHistory'])->name('employees.job-history');
        Route::get('employees/{employee}/contracts', [ContractController::class, 'index'])->name('employees.contracts.index');
        Route::post('employees/{employee}/contracts', [ContractController::class, 'store'])->name('employees.contracts.store');
    });

    Route::whereUuid('contract')->group(function (): void {
        Route::patch('contracts/{contract}', [ContractController::class, 'update'])->name('contracts.update');
        Route::delete('contracts/{contract}', [ContractController::class, 'destroy'])->name('contracts.destroy');
        Route::get('contracts/{contract}/file', [ContractController::class, 'file'])->name('contracts.file');
    });
});

// Signed-URL targets (no token; the URL is issued by the authorized endpoints above and expires after 5 minutes).
Route::middleware('signed')->group(function (): void {
    Route::get('files/employee-photos/{employee}', [SignedFileController::class, 'photo'])
        ->whereUuid('employee')
        ->name('employees.photo.download');
    Route::get('files/contracts/{contract}', [SignedFileController::class, 'contract'])
        ->whereUuid('contract')
        ->name('contracts.file.download');
});
