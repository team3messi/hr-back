<?php

declare(strict_types=1);

namespace Modules\Employees\Actions;

use Modules\Employees\Models\ContractPhoto;
use Modules\Employees\Services\PrivateFiles;
use Modules\Identity\Models\User;
use Modules\Shared\Http\Middleware\EnsureSignedRequesterUsable;

/** A short-lived signed URL for one contract photo; the requester is part of it (audited on download). */
final readonly class CreateContractPhotoUrl
{
    public function __construct(private PrivateFiles $files) {}

    /** @return array{url: string, expires_at: string} */
    public function handle(ContractPhoto $photo, User $requester): array
    {
        return $this->files->temporaryUrl('contracts.photo.download', [
            'contract' => $photo->contract_id,
            'photo' => $photo->id,
            'user' => $requester->id,
            EnsureSignedRequesterUsable::STAMP_PARAMETER => EnsureSignedRequesterUsable::passwordStamp($requester),
        ]);
    }
}
