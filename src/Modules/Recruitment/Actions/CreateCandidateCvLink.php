<?php

declare(strict_types=1);

namespace Modules\Recruitment\Actions;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\URL;
use Modules\Identity\Models\User;
use Modules\Recruitment\Models\Candidate;
use Modules\Shared\Http\Middleware\EnsureSignedRequesterUsable;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** R4: a 5-minute signed link to the CV, bound to the requester (`by`) and their password stamp; 404 without a CV. */
final class CreateCandidateCvLink
{
    /** @return array{url: string, expires_at: string} */
    public function handle(Candidate $candidate, User $requester): array
    {
        if ($candidate->cv_path === null) {
            throw new NotFoundHttpException;
        }

        $expiresAt = Carbon::now()->addMinutes(EnsureSignedRequesterUsable::LINK_MINUTES);

        return [
            'url' => URL::temporarySignedRoute('recruitment.candidates.cv-file', $expiresAt, [
                'candidate' => $candidate->id,
                'by' => $requester->id,
                EnsureSignedRequesterUsable::STAMP_PARAMETER => EnsureSignedRequesterUsable::passwordStamp($requester),
            ]),
            'expires_at' => $expiresAt->toIso8601String(),
        ];
    }
}
