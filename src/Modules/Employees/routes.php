<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Modules\Employees\Http\Controllers\AllContractsController;
use Modules\Employees\Http\Controllers\ContractController;
use Modules\Employees\Http\Controllers\EmployeeController;
use Modules\Employees\Http\Controllers\EmploymentTypeController;
use Modules\Employees\Http\Controllers\SignedFileController;
use Modules\Employees\Http\Controllers\TerminationRequestController;
use Modules\Employees\Http\Middleware\HideEmployeeFromBearerOutsider;
use Modules\Shared\Http\Middleware\EnsureSignedRequesterUsable;

/*
| Employees module: profiles, job history, photos and contracts. Mounted under /api/v1 with the `api` middleware group.
*/

Route::middleware(['auth:sanctum', 'account.usable'])->group(function (): void {
    // V52: the editable employment / contract types list.
    Route::get('employment-types', [EmploymentTypeController::class, 'index'])->name('employment-types.index');
    Route::post('employment-types', [EmploymentTypeController::class, 'store'])->name('employment-types.store');
    Route::patch('employment-types/{employmentType}', [EmploymentTypeController::class, 'update'])->whereUuid('employmentType')->name('employment-types.update');
    Route::delete('employment-types/{employmentType}', [EmploymentTypeController::class, 'destroy'])->whereUuid('employmentType')->name('employment-types.destroy');

    Route::get('me/profile', [EmployeeController::class, 'me'])->name('me.profile');
    Route::patch('me/profile', [EmployeeController::class, 'updateMe'])->name('me.profile.update'); // W-4
    Route::post('me/photo', [EmployeeController::class, 'uploadMyPhoto'])->name('me.photo.upload');  // W-3

    Route::get('employees', [EmployeeController::class, 'index'])->name('employees.index');
    // B2-2: the employee picker (throttled).
    Route::get('employees/options', [EmployeeController::class, 'options'])->middleware('throttle:60,1')->name('employees.options');
    Route::post('employees', [EmployeeController::class, 'store'])->name('employees.store');

    Route::whereUuid('employee')->middleware('visible:employee')->group(function (): void { // A.18: outside your scope → 404
        Route::get('employees/{employee}', [EmployeeController::class, 'show'])->name('employees.show');
        Route::patch('employees/{employee}', [EmployeeController::class, 'update'])->name('employees.update');
        Route::post('employees/{employee}/terminate', [EmployeeController::class, 'terminate'])->name('employees.terminate');
        Route::post('employees/{employee}/photo', [EmployeeController::class, 'uploadPhoto'])->name('employees.photo.upload');
        Route::get('employees/{employee}/photo', [EmployeeController::class, 'photo'])->name('employees.photo');
        Route::get('employees/{employee}/job-history', [EmployeeController::class, 'jobHistory'])->name('employees.job-history');
        Route::get('employees/{employee}/overview', [EmployeeController::class, 'overview'])->name('employees.overview'); // W-2
        Route::get('employees/{employee}/contracts', [ContractController::class, 'index'])->name('employees.contracts.index');
        Route::post('employees/{employee}/contracts', [ContractController::class, 'store'])->name('employees.contracts.store');
    });

    // V19: terminations of protected account holders, decided by the CEO / Deputy CEO.
    Route::get('termination-requests', [TerminationRequestController::class, 'index'])->name('termination-requests.index');
    // B2-4: the show takes the plain id (no model binding): hidden and unknown ids answer the same 404.
    Route::get('termination-requests/{termination}', [TerminationRequestController::class, 'show'])->whereUuid('termination')->name('termination-requests.show');
    Route::whereUuid('terminationRequest')->group(function (): void {
        Route::post('termination-requests/{terminationRequest}/approve', [TerminationRequestController::class, 'approve'])->name('termination-requests.approve');
        Route::post('termination-requests/{terminationRequest}/reject', [TerminationRequestController::class, 'reject'])->name('termination-requests.reject');
        Route::post('termination-requests/{terminationRequest}/cancel', [TerminationRequestController::class, 'cancel'])->name('termination-requests.cancel');
    });

    Route::get('contracts', AllContractsController::class)->name('contracts.index'); // F5: HR only
    Route::post('contracts', [ContractController::class, 'storeWithPhotos'])->name('contracts.store'); // with photos
    Route::whereUuid('contract')->group(function (): void {
        Route::patch('contracts/{contract}', [ContractController::class, 'update'])->name('contracts.update');
        Route::delete('contracts/{contract}', [ContractController::class, 'destroy'])->name('contracts.destroy');
        Route::get('contracts/{contract}/file', [ContractController::class, 'file'])->name('contracts.file');
        Route::get('contracts/{contract}/photos/{photo}', [ContractController::class, 'photo'])->whereUuid('photo')->name('contracts.photo');
    });
});

// Signed-URL targets (no token; the URL is issued by the authorized endpoints above and expires after 5 minutes).
// The photo first hides the employee from a Bearer caller who may not see them (A.18: 404), then checks the signature.
Route::get('files/employee-photos/{employee}', [SignedFileController::class, 'photo'])
    ->whereUuid('employee')
    ->middleware([HideEmployeeFromBearerOutsider::class, 'signed', EnsureSignedRequesterUsable::class.':by,404'])
    ->name('employees.photo.download');

Route::middleware('signed')->group(function (): void {
    Route::get('files/contracts/{contract}', [SignedFileController::class, 'contract'])
        ->whereUuid('contract')
        ->middleware(EnsureSignedRequesterUsable::class.':user,404')
        ->name('contracts.file.download');
    Route::get('files/contracts/{contract}/photos/{photo}', [SignedFileController::class, 'contractPhoto'])
        ->whereUuid(['contract', 'photo'])
        ->middleware(EnsureSignedRequesterUsable::class.':user,404')
        ->name('contracts.photo.download');
});
