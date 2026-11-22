<?php

declare(strict_types=1);

namespace Modules\Exports\Actions;

use Illuminate\Support\Facades\URL;
use Modules\Exports\Enums\ExportStatus;
use Modules\Exports\Models\Export;
use Modules\Identity\Models\User;
use Modules\Shared\Http\Middleware\EnsureSignedRequesterUsable;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/** A 5-minute signed link to the requester's own finished export (`by` = the requester); 409 while not done. */
final readonly class CreateExportDownloadLink
{
    public const int MINUTES = EnsureSignedRequesterUsable::LINK_MINUTES;

    /** @return array{url: string, expires_at: string} */
    public function handle(Export $export, User $requester): array
    {
        if ($export->currentStatus() !== ExportStatus::Done) {
            throw new ConflictHttpException(__('exports.not_ready'));
        }

        $expiresAt = now()->addMinutes(self::MINUTES);

        return [
            'url' => URL::temporarySignedRoute('exports.file', $expiresAt, ['export' => $export->id, 'by' => $requester->id, EnsureSignedRequesterUsable::STAMP_PARAMETER => EnsureSignedRequesterUsable::passwordStamp($requester)]),
            'expires_at' => $expiresAt->toIso8601String(),
        ];
    }
}
