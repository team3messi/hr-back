<?php

declare(strict_types=1);

namespace Modules\Letters\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Modules\Identity\Models\User;
use Modules\Letters\Enums\ThankYouStatus;
use Modules\Letters\Http\Requests\Concerns\ResolvesLetter;
use Modules\Letters\Models\ThankYouLetter;
use Modules\Letters\Policies\LetterAccess;
use Modules\Letters\Services\LetterDocuments;
use Modules\Requests\Services\AttachmentStore;

/**
 * Every action on ONE thank-you letter, by route name (authorize before validation; unseen → 404):
 *  - show: full viewers, or the employee's manager (summary); pdf-link: full viewers;
 *  - update / cancel: thank_you.draft, never on a letter to oneself; approve: thank_you.approve (the CEO), or the
 *    Deputy CEO for a letter to the CEO, never one's own;
 *  - acknowledge: the employee; signed-copy: staff, once issued.
 */
final class ThankYouLetterRequest extends FormRequest
{
    /** @use ResolvesLetter<ThankYouLetter> */
    use ResolvesLetter;

    public function authorize(): bool
    {
        $access = app(LetterAccess::class);

        return $this->authorizeLetter(
            ThankYouLetter::class,
            'letter',
            fn (User $user, ThankYouLetter $letter): bool => $access->thankYouFull($user, $letter) || $access->thankYouSummary($user, $letter),
            fn (User $user, ThankYouLetter $letter): bool => match ($this->route()?->getName()) {
                'thank-you-letters.show' => true,
                'thank-you-letters.pdf-link' => $access->thankYouFull($user, $letter),
                'thank-you-letters.update', 'thank-you-letters.cancel' => $access->canDraftThankYouFor($user, $letter->employee_id),
                'thank-you-letters.approve' => $access->canApproveThankYou($user, $letter),
                'thank-you-letters.acknowledge' => $user->employee_id === $letter->employee_id,
                'thank-you-letters.signed-copy' => $access->thankYouStaff($user),
                default => false,
            },
        );
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return match ($this->route()?->getName()) {
            'thank-you-letters.update' => [
                'subject' => ['sometimes', 'string', 'max:255'],
                /** Plain text (replaces the letter text); {{number}} / {{date}} are filled at issue. */
                'body' => ['sometimes', 'string', 'max:20000'],
            ],
            'thank-you-letters.signed-copy' => ['file' => ['required', ...AttachmentStore::rules()]],
            default => [],
        };
    }

    public function letter(): ThankYouLetter
    {
        return $this->resolvedLetter();
    }

    public function isFullView(): bool
    {
        return app(LetterAccess::class)->thankYouFull($this->viewer(), $this->letter());
    }

    public function documentTypeId(): string
    {
        return app(LetterDocuments::class)->typeId(LetterDocuments::THANK_YOU);
    }

    public function isIssued(): bool
    {
        return $this->letter()->status === ThankYouStatus::Issued;
    }
}
