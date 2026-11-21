<?php

declare(strict_types=1);

namespace Modules\Letters\Actions;

use Carbon\CarbonInterface;
use Modules\Identity\Models\User;
use Modules\Letters\Contracts\LetterRenderer;
use Modules\Letters\Contracts\RenderedLetter;
use Modules\Letters\Enums\LetterKind;
use Modules\Letters\Enums\ThankYouStatus;
use Modules\Letters\Enums\WarningDecision;
use Modules\Letters\Models\ThankYouLetter;
use Modules\Letters\Models\Warning;
use Modules\Letters\Policies\LetterAccess;
use Modules\Letters\Services\WarningLetter;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Serves a letter PDF from its FROZEN text (signed link): re-checks the signed user's access at download time.
 * Thank-you: full viewers (a draft carries the DRAFT watermark). Warning: HR / the Deputy CEO once a letter text
 * exists, the employee once informed of an approved warning.
 */
final readonly class StreamLetterPdf
{
    public function __construct(
        private LetterRenderer $renderer,
        private LetterAccess $access,
    ) {}

    public function handle(string $type, string $id, ?string $userId): Response
    {
        $user = $userId === null ? null : User::query()->find($userId);

        if (! $user instanceof User || ! $user->is_active) {
            throw new NotFoundHttpException;
        }

        [$letter, $number, $date, $name] = match ($type) {
            'thank-you' => $this->thankYou($id, $user),
            'warning' => $this->warning($id, $user),
            default => throw new NotFoundHttpException,
        };

        return new Response($this->renderer->pdf($letter, $number, $date), Response::HTTP_OK, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, $name, $name),
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'no-store, private',
        ]);
    }

    /** @return array{RenderedLetter, ?string, ?CarbonInterface, string} */
    private function thankYou(string $id, User $user): array
    {
        $letter = ThankYouLetter::query()->find($id);

        if (! $letter instanceof ThankYouLetter || $letter->status === ThankYouStatus::Cancelled || ! $this->access->thankYouFull($user, $letter)) {
            throw new NotFoundHttpException;
        }

        return [
            new RenderedLetter(LetterKind::ThankYou, $letter->template_id, $letter->subject, $letter->body),
            $letter->number,
            $letter->issued_at,
            ($letter->number ?? 'draft').'.pdf',
        ];
    }

    /** @return array{RenderedLetter, ?string, ?CarbonInterface, string} */
    private function warning(string $id, User $user): array
    {
        $warning = Warning::query()->find($id);

        $allowed = $warning instanceof Warning && $warning->body !== null && $warning->decision === WarningDecision::Approved
            && ($this->access->warningFull($user, $warning) || ($this->access->warningAsEmployee($user, $warning) && $warning->informed_at !== null));

        if (! $allowed) {
            throw new NotFoundHttpException;
        }

        return [WarningLetter::rendered($warning), $warning->number, $warning->decided_at, ($warning->number ?? 'warning').'.pdf'];
    }
}
