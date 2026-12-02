<?php

declare(strict_types=1);

namespace Modules\Employees\Actions;

use Modules\Employees\Models\Contract;
use Modules\Employees\Models\ContractPhoto;
use Modules\Employees\Services\PrivateFiles;
use Modules\Shared\Enums\AuditAction;
use Modules\Shared\Services\AuditLogger;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** Streams one contract photo for a valid signed URL and records the download against the user who asked. */
final readonly class DownloadContractPhoto
{
    public function __construct(
        private PrivateFiles $files,
        private AuditLogger $audit,
    ) {}

    public function handle(Contract $contract, ContractPhoto $photo, ?string $requesterUserId): StreamedResponse
    {
        if ($photo->contract_id !== $contract->id || ! $this->files->disk()->exists($photo->file_path)) {
            throw new NotFoundHttpException(__('employees.no_contract_file'));
        }

        $this->audit->record(
            AuditAction::DocumentDownloaded,
            $contract,
            meta: ['kind' => 'contract_photo', 'employee_id' => $contract->employee_id, 'file' => $photo->file_original_name],
            actorUserId: $requesterUserId,
        );

        return $this->files->hardened($this->files->disk()->download($photo->file_path, $photo->file_original_name));
    }
}
