<?php

declare(strict_types=1);

namespace Modules\Documents\Services;

use Illuminate\Support\Facades\Storage;
use Modules\Documents\Actions\UploadEmployeeDocument;
use Modules\Documents\Models\DocumentType;
use Modules\Documents\Models\EmployeeDocument;
use Modules\Employees\Models\Contract;

/**
 * V50 (owner): a contract's files are documents of the employee too. Each stored contract file appears in the
 * employee's file under the system type `employment_contract`, pointing at the SAME stored file (never copied).
 * Who may see them follows CONTRACT access, not document access (EmployeeDocumentPolicy): the employee and
 * `contracts.view_all` only, because a contract carries the salary.
 */
final class ContractDocuments
{
    public const string TYPE_CODE = 'employment_contract';

    /** Files one contract file in the employee's documents; the same stored file is filed once. */
    public function file(Contract $contract, string $path, string $originalName, ?int $page = null): void
    {
        if (EmployeeDocument::query()->withTrashed()->where('file_path', $path)->exists()) {
            return;
        }

        $disk = Storage::disk(UploadEmployeeDocument::DISK);
        $title = __('documents.contract_title', ['date' => $contract->starts_on->toDateString()], 'ar');

        EmployeeDocument::query()->create([
            'employee_id' => $contract->employee_id,
            'document_type_id' => $this->type()->id,
            'title' => $page === null ? $title : $title.' ('.$page.')',
            'file_path' => $path,
            'original_name' => mb_substr($originalName, 0, 255),
            'mime_type' => $disk->exists($path) ? ($disk->mimeType($path) ?: 'application/octet-stream') : 'application/octet-stream',
            'size_bytes' => $disk->exists($path) ? $disk->size($path) : 0,
            'expires_on' => null,
            'uploaded_by_user_id' => $contract->created_by_user_id,
        ]);
    }

    /** A deleted contract leaves the employee's documents too (soft delete: the records and files are kept). */
    public function withdraw(Contract $contract): void
    {
        $paths = array_filter([$contract->file_path, ...$contract->photos()->pluck('file_path')->all()]);

        EmployeeDocument::query()
            ->where('employee_id', $contract->employee_id)
            ->whereIn('file_path', $paths)
            ->get()
            ->each(fn (EmployeeDocument $document) => $document->delete());
    }

    private function type(): DocumentType
    {
        return DocumentType::query()->where('code', self::TYPE_CODE)->first() ?? DocumentType::query()->forceCreate([
            'code' => self::TYPE_CODE,
            'name_ar' => 'عقد العمل',
            'name_en' => 'Employment contract',
            'visible_to_manager' => false,
            'is_financial' => false,
            'has_expiry' => false,
            'is_active' => true,
        ]);
    }
}
