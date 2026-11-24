<?php

declare(strict_types=1);

namespace Modules\Letters\Actions;

use Illuminate\Auth\Access\AuthorizationException;
use Modules\Employees\Models\Employee;
use Modules\Identity\Models\User;
use Modules\Letters\Contracts\LetterRenderer;
use Modules\Letters\Enums\LetterKind;
use Modules\Letters\Enums\ThankYouStatus;
use Modules\Letters\Events\ThankYouLetterDrafted;
use Modules\Letters\Models\ThankYouLetter;
use Modules\Letters\Services\EmployeeLetterValues;

/** G3 / V10: HR or the CEO drafts a thank-you letter from the active template (editable until the CEO issues it). */
final readonly class DraftThankYouLetter
{
    public function __construct(
        private LetterRenderer $renderer,
        private EmployeeLetterValues $values,
    ) {}

    public function handle(User $drafter, string $employeeId, string $subject, string $reason): ThankYouLetter
    {
        $employee = Employee::query()->findOrFail($employeeId);

        // The RESOLVED id (canonical, lower-case): an upper-case UUID passes validation but must not skip this check.
        if ($drafter->employee_id === $employee->id) {
            throw new AuthorizationException(__('letters.cannot_draft_self'));
        }

        $letter = $this->renderer->render(LetterKind::ThankYou, [...$this->values->for($employee), 'reason' => $reason]);

        $draft = ThankYouLetter::query()->create([
            'employee_id' => $employee->id,
            'template_id' => $letter->templateId,
            'subject' => $subject,
            'body' => $letter->bodyHtml,
            'status' => ThankYouStatus::Draft,
            'drafted_by_user_id' => $drafter->id,
        ]);
        ThankYouLetterDrafted::dispatch($draft->id, $drafter->id);

        return $draft;
    }
}
