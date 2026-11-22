<?php

declare(strict_types=1);

namespace Modules\Documents\Actions;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\URL;
use Modules\Documents\Models\EmployeeDocument;
use Modules\Identity\Models\User;
use Modules\Shared\Http\Middleware\EnsureSignedRequesterUsable;

/**
 * A temporary signed URL (5 minutes) to the file route. The requesting user is part of the
 * signed parameters so the download is audited against them.
 */
final class CreateDocumentDownloadLink
{
    public const int URL_MINUTES = EnsureSignedRequesterUsable::LINK_MINUTES;

    /** @return array{url: string, expires_at: string} */
    public function handle(EmployeeDocument $document, User $requester): array
    {
        $expiresAt = Carbon::now()->addMinutes(self::URL_MINUTES);

        return [
            'url' => URL::temporarySignedRoute('documents.file', $expiresAt, ['document' => $document->id, 'by' => $requester->id, EnsureSignedRequesterUsable::STAMP_PARAMETER => EnsureSignedRequesterUsable::passwordStamp($requester)]),
            'expires_at' => $expiresAt->toIso8601String(),
        ];
    }
}
