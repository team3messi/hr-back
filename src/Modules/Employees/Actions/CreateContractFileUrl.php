<?php

declare(strict_types=1);

namespace Modules\Employees\Actions;

use Modules\Employees\Models\Contract;
use Modules\Employees\Services\PrivateFiles;
use Modules\Identity\Models\User;
use Modules\Shared\Http\Middleware\EnsureSignedRequesterUsable;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * A short-lived signed URL for the contract's signed file. The requesting user is part of the
 * signed URL so the download can be attributed to them in the audit log.
 */
final readonly class CreateContractFileUrl
{
    public function __construct(private PrivateFiles $files) {}

    /** @return array{url: string, expires_at: string} */
    public function handle(Contract $contract, User $requester): array
    {
        if ($contract->file_path === null) {
            throw new NotFoundHttpException(__('employees.no_contract_file'));
        }

        return $this->files->temporaryUrl('contracts.file.download', [
            'contract' => $contract->id,
            'user' => $requester->id,
            EnsureSignedRequesterUsable::STAMP_PARAMETER => EnsureSignedRequesterUsable::passwordStamp($requester),
        ]);
    }
}
