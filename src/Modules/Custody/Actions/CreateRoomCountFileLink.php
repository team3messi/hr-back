<?php

declare(strict_types=1);

namespace Modules\Custody\Actions;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\URL;
use Modules\Custody\Models\InventoryCount;
use Modules\Identity\Models\User;
use Modules\Shared\Http\Middleware\EnsureSignedRequesterUsable;

/** §5: a 5-minute signed link to a room count's form (pdf | docx), bound to the requester (`by`) and their password stamp. */
final class CreateRoomCountFileLink
{
    /** @return array{url: string, expires_at: string} */
    public function handle(InventoryCount $count, User $requester, string $format): array
    {
        $expiresAt = Carbon::now()->addMinutes(EnsureSignedRequesterUsable::LINK_MINUTES);

        return [
            'url' => URL::temporarySignedRoute('custody.counts.form-file', $expiresAt, [
                'count' => $count->id,
                'format' => $format,
                'by' => $requester->id,
                EnsureSignedRequesterUsable::STAMP_PARAMETER => EnsureSignedRequesterUsable::passwordStamp($requester),
            ]),
            'expires_at' => $expiresAt->toIso8601String(),
        ];
    }
}
