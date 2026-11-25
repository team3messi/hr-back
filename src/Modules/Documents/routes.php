<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Modules\Documents\Http\Controllers\DocumentTypeController;
use Modules\Documents\Http\Controllers\EmployeeDocumentController;
use Modules\Shared\Http\Middleware\EnsureSignedRequesterUsable;

Route::middleware(['auth:sanctum', 'account.usable'])->group(function (): void {
    Route::get('document-types', [DocumentTypeController::class, 'index'])->name('document-types.index');
    Route::post('document-types', [DocumentTypeController::class, 'store'])->name('document-types.store');
    Route::patch('document-types/{documentType}', [DocumentTypeController::class, 'update'])->name('document-types.update');

    Route::get('employees/{employee}/documents', [EmployeeDocumentController::class, 'index'])->middleware('visible:employee')->name('employees.documents.index');
    Route::post('employees/{employee}/documents', [EmployeeDocumentController::class, 'store'])->middleware('visible:employee')->name('employees.documents.store');

    Route::get('documents/{document}/download', [EmployeeDocumentController::class, 'downloadLink'])->name('documents.download');
    Route::delete('documents/{document}', [EmployeeDocumentController::class, 'destroy'])->name('documents.destroy');
    Route::post('documents/{document}/restore', [EmployeeDocumentController::class, 'restore'])->withTrashed()->name('documents.restore');
});

// Signed, short-lived URL from documents/{id}/download: no auth header, the signature is the access check.
Route::get('documents/{document}/file', [EmployeeDocumentController::class, 'file'])
    ->middleware(['signed', EnsureSignedRequesterUsable::class.':by,404'])
    ->name('documents.file');
