<?php

declare(strict_types=1);

namespace Modules\Letters\Actions;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\URL;
use Modules\Identity\Models\User;
use Modules\Shared\Http\Middleware\EnsureSignedRequesterUsable;

/** A 5-minute signed link to a letter's PDF (thank-you | warning); the download re-checks the user's access. */
final class CreateLetterPdfLink
{
    public const int URL_MINUTES = EnsureSignedRequesterUsable::LINK_MINUTES;

    /** @return array{url: string, expires_at: string} */
    public function handle(string $type, string $id, User $requester): array
    {
        $expiresAt = Carbon::now()->addMinutes(self::URL_MINUTES);

        return [
            'url' => URL::temporarySignedRoute('letters.pdf', $expiresAt, ['type' => $type, 'id' => $id, 'by' => $requester->id, EnsureSignedRequesterUsable::STAMP_PARAMETER => EnsureSignedRequesterUsable::passwordStamp($requester)]),
            'expires_at' => $expiresAt->toIso8601String(),
        ];
    }
}
