<?php

declare(strict_types=1);

namespace Modules\Store\Actions;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\URL;
use Modules\Identity\Models\User;
use Modules\Shared\Http\Middleware\EnsureSignedRequesterUsable;
use Modules\Store\Models\Handover;

/** A3: a 5-minute signed link to the handover's printable record, bound to the requester (`by`), like the other files. */
final class CreateHandoverPrintLink
{
    public const int URL_MINUTES = EnsureSignedRequesterUsable::LINK_MINUTES;

    /** @return array{url: string, expires_at: string} */
    public function handle(Handover $handover, User $requester): array
    {
        $expiresAt = Carbon::now()->addMinutes(self::URL_MINUTES);

        return [
            'url' => URL::temporarySignedRoute('handovers.print-file', $expiresAt, ['handover' => $handover->id, 'by' => $requester->id, EnsureSignedRequesterUsable::STAMP_PARAMETER => EnsureSignedRequesterUsable::passwordStamp($requester)]),
            'expires_at' => $expiresAt->toIso8601String(),
        ];
    }
}
