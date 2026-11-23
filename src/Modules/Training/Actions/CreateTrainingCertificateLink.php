<?php

declare(strict_types=1);

namespace Modules\Training\Actions;

use Illuminate\Support\Facades\URL;
use Modules\Identity\Models\User;
use Modules\Shared\Http\Middleware\EnsureSignedRequesterUsable;
use Modules\Training\Models\Training;

/**
 * T2: the certificate is served only through a 5-minute signed link bound to the requester (and their password stamp);
 * the file route (TrainingCertificateFiles) re-checks the requester at open.
 */
final readonly class CreateTrainingCertificateLink
{
    /** @return array{url: string, expires_at: string} */
    public function handle(Training $training, User $requester): array
    {
        $expiresAt = now()->addMinutes(EnsureSignedRequesterUsable::LINK_MINUTES);

        return [
            'url' => URL::temporarySignedRoute('trainings.certificate.file', $expiresAt, [
                'training' => $training->id,
                'by' => $requester->id,
                EnsureSignedRequesterUsable::STAMP_PARAMETER => EnsureSignedRequesterUsable::passwordStamp($requester),
            ]),
            'expires_at' => $expiresAt->toIso8601String(),
        ];
    }
}
