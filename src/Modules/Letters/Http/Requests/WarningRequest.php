<?php

declare(strict_types=1);

namespace Modules\Letters\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\Rule;
use Modules\Identity\Enums\Permission;
use Modules\Identity\Models\User;
use Modules\Letters\Enums\WarningDecision;
use Modules\Letters\Enums\WarningLevel;
use Modules\Letters\Http\Requests\Concerns\ResolvesLetter;
use Modules\Letters\Models\Warning;
use Modules\Letters\Policies\LetterAccess;
use Modules\Letters\Services\LetterDocuments;
use Modules\Requests\Services\AttachmentStore;

/**
 * Every action on ONE warning case, by route name (authorize before validation; a case you can't see → 404):
 * show (HR, Administration, the employee from "recorded", the recommender); record / dismiss / propose / inform /
 * signed-copy (warnings.manage, HR); decide (warnings.decide, Administration); respond (the employee); pdf-link (HR /
 * Administration, or the employee once informed of an approved warning).
 */
final class WarningRequest extends FormRequest
{
    /** @use ResolvesLetter<Warning> */
    use ResolvesLetter;

    public function authorize(): bool
    {
        $access = app(LetterAccess::class);

        return $this->authorizeLetter(
            Warning::class,
            'warning',
            fn (User $user, Warning $warning): bool => $access->warningFull($user, $warning) || $access->warningAsEmployee($user, $warning) || $access->warningAsRecommender($user, $warning),
            fn (User $user, Warning $warning): bool => match ($this->route()?->getName()) {
                'warnings.show' => true,
                // Nobody acts on a case about themselves.
                'warnings.record', 'warnings.propose', 'warnings.inform', 'warnings.signed-copy', 'warnings.dismiss' => ! $access->isSubject($user, $warning) && $user->can(Permission::WarningsManage->value),
                'warnings.decide' => ! $access->isSubject($user, $warning) && $user->can(Permission::WarningsDecide->value),
                'warnings.respond' => $user->employee_id === $warning->employee_id,
                'warnings.pdf-link' => $access->warningFull($user, $warning) || ($access->warningAsEmployee($user, $warning) && $warning->informed_at !== null),
                default => false,
            },
        );
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return match ($this->route()?->getName()) {
            'warnings.respond' => [
                'response' => ['required', 'string', 'max:10000'],
                /** Optional supporting file (PDF/JPG/PNG, 10 MB). */
                'file' => ['sometimes', ...AttachmentStore::rules()],
            ],
            'warnings.propose' => [
                /** note (لفت نظر) | warning (إنذار) | final_warning (إنذار نهائي) */
                'level' => ['required', Rule::enum(WarningLevel::class)],
                'proposal_text' => ['required', 'string', 'max:10000'],
            ],
            'warnings.decide' => [
                /** approved | rejected */
                'decision' => ['required', Rule::enum(WarningDecision::class)],
                /** Required when rejecting; on approval it fills {{decision_note}} in the letter. */
                'note' => ['required_if:decision,rejected', 'nullable', 'string', 'max:5000'],
            ],
            'warnings.signed-copy' => ['file' => ['required', ...AttachmentStore::rules()]],
            'warnings.dismiss' => [
                /** Shown to the recommending manager. */
                'reason' => ['required', 'string', 'max:5000'],
            ],
            default => [],
        };
    }

    public function warning(): Warning
    {
        return $this->resolvedLetter();
    }

    public function uploaded(): ?UploadedFile
    {
        $file = $this->file('file');

        return $file instanceof UploadedFile ? $file : null;
    }

    public function optionalString(string $key): ?string
    {
        return $this->filled($key) ? $this->string($key)->toString() : null;
    }

    public function documentTypeId(): string
    {
        return app(LetterDocuments::class)->typeId(LetterDocuments::WARNING);
    }
}
