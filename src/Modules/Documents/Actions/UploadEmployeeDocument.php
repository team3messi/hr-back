<?php

declare(strict_types=1);

namespace Modules\Documents\Actions;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Modules\Documents\Models\DocumentType;
use Modules\Documents\Models\EmployeeDocument;
use Modules\Employees\Models\Employee;
use RuntimeException;
use Throwable;

/**
 * Stores a document file on the private disk under employee-documents/{employee_id}/ and records it.
 * An expiry date is only allowed when the type has_expiry.
 */
final class UploadEmployeeDocument
{
    public const string DISK = 'local';

    public function handle(
        Employee $employee,
        string $documentTypeId,
        UploadedFile $file,
        ?string $title,
        ?string $expiresOn,
        ?string $uploadedByUserId,
    ): EmployeeDocument {
        $type = DocumentType::query()->findOrFail($documentTypeId);

        if ($expiresOn !== null && ! $type->has_expiry) {
            throw ValidationException::withMessages(['expires_on' => __('documents.expiry_not_allowed')]);
        }

        // Extension detected from the content (never the client's file name), so the stored name
        // cannot carry e.g. ".html"; the mimes rule guarantees a detectable pdf/jpg/png.
        $extension = $file->extension();

        if ($extension === null) {
            throw new RuntimeException('Could not detect the uploaded document type.');
        }

        $path = $file->storeAs("employee-documents/{$employee->id}", Str::uuid7()->toString().'.'.strtolower($extension), self::DISK);

        if ($path === false) {
            throw new RuntimeException('Could not store the uploaded document.');
        }

        try {
            $document = EmployeeDocument::query()->create([
                'employee_id' => $employee->id,
                'document_type_id' => $type->id,
                'title' => $title,
                'file_path' => $path,
                'original_name' => $file->getClientOriginalName(),
                'mime_type' => $file->getMimeType() ?? 'application/octet-stream',
                'size_bytes' => $file->getSize(),
                'expires_on' => $expiresOn,
                'uploaded_by_user_id' => $uploadedByUserId,
            ]);
        } catch (Throwable $e) {
            Storage::disk(self::DISK)->delete($path);

            throw $e;
        }

        return $document->load('documentType');
    }
}
