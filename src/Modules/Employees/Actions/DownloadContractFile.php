<?php

declare(strict_types=1);

namespace Modules\Employees\Actions;

use Modules\Employees\Models\Contract;
use Modules\Employees\Services\PrivateFiles;
use Modules\Shared\Enums\AuditAction;
use Modules\Shared\Services\AuditLogger;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Streams the signed contract file for a valid signed URL and records the download
 * (DocumentDownloaded) against the user who requested the URL.
 */
final readonly class DownloadContractFile
{
    public function __construct(
        private PrivateFiles $files,
        private AuditLogger $audit,
    ) {}

    public function handle(Contract $contract, ?string $requesterUserId): StreamedResponse
    {
        $path = $contract->file_path;

        if ($path === null || ! $this->files->disk()->exists($path)) {
            throw new NotFoundHttpException(__('employees.no_contract_file'));
        }

        $this->audit->record(
            AuditAction::DocumentDownloaded,
            $contract,
            meta: ['kind' => 'contract_file', 'employee_id' => $contract->employee_id, 'file' => $contract->file_original_name],
            actorUserId: $requesterUserId,
        );

        return $this->files->hardened($this->files->disk()->download($path, $contract->file_original_name));
    }
}
