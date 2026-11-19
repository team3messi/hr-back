<?php

declare(strict_types=1);

namespace Modules\Letters\Actions;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Modules\Documents\Actions\UploadEmployeeDocument;
use Modules\Documents\Models\EmployeeDocument;
use Modules\Employees\Models\Employee;
use Modules\Identity\Models\User;
use RuntimeException;
use Throwable;

/**
 * G1 "the PDF is archived into the employee file": stores a generated letter PDF as an employee document (private
 * disk, same folder and rules as uploaded documents) of the given type. Joins the caller's transaction; the file is
 * deleted again when the database write fails or the caller's transaction rolls back. Used by thank-you letters, warnings (worker 4) and contract letters
 * (worker 3).
 */
final class ArchiveLetterToEmployeeFile
{
    public function handle(Employee $employee, string $documentTypeId, string $title, string $pdfBytes, ?User $actor): EmployeeDocument
    {
        if (! str_starts_with($pdfBytes, '%PDF')) {
            throw new RuntimeException('Only a generated PDF can be archived.');
        }

        $path = "employee-documents/{$employee->id}/".Str::uuid7()->toString().'.pdf';
        $disk = Storage::disk(UploadEmployeeDocument::DISK);

        if (! $disk->put($path, $pdfBytes)) {
            throw new RuntimeException('Could not store the letter PDF.');
        }

        // Inside a caller's transaction: if THAT rolls back later (after this insert), the file must go too.
        if (DB::transactionLevel() > 0) {
            DB::afterRollBack(fn () => $disk->delete($path));
        }

        try {
            return DB::transaction(fn (): EmployeeDocument => EmployeeDocument::query()->create([
                'employee_id' => $employee->id,
                'document_type_id' => $documentTypeId,
                'title' => mb_substr($title, 0, 255),
                'file_path' => $path,
                'original_name' => Str::slug(mb_substr($title, 0, 80)) !== '' ? Str::slug(mb_substr($title, 0, 80)).'.pdf' : 'letter.pdf',
                'mime_type' => 'application/pdf',
                'size_bytes' => strlen($pdfBytes),
                'expires_on' => null,
                'uploaded_by_user_id' => $actor?->id,
            ]));
        } catch (Throwable $e) {
            $disk->delete($path);

            throw $e;
        }
    }
}
