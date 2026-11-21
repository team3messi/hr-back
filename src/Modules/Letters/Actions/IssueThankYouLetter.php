<?php

declare(strict_types=1);

namespace Modules\Letters\Actions;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Identity\Models\User;
use Modules\Letters\Contracts\LetterRenderer;
use Modules\Letters\Contracts\RenderedLetter;
use Modules\Letters\Enums\LetterKind;
use Modules\Letters\Enums\ThankYouStatus;
use Modules\Letters\Events\ThankYouLetterIssued;
use Modules\Letters\Models\ThankYouLetter;
use Modules\Letters\Policies\LetterAccess;
use Modules\Letters\Services\LetterDocuments;
use Modules\Shared\Services\DocumentNumber;

/**
 * G3: the CEO's approval issues the letter (the DEPUTY CEO's for a letter to the CEO, V10; nobody approves their own): TL-YYYY-NNNN number (gapless, inside the transaction), the text frozen,
 * the PDF archived into the employee file (a type visible to managers), the employee notified to acknowledge.
 */
final readonly class IssueThankYouLetter
{
    public function __construct(
        private DocumentNumber $numbers,
        private LetterRenderer $renderer,
        private ArchiveLetterToEmployeeFile $archive,
        private LetterDocuments $documents,
        private LetterAccess $access,
    ) {}

    public function handle(ThankYouLetter $letter, User $ceo): ThankYouLetter
    {
        return DB::transaction(function () use ($letter, $ceo): ThankYouLetter {
            $letter = ThankYouLetter::query()->with('employee')->lockForUpdate()->findOrFail($letter->id);

            if ($letter->status !== ThankYouStatus::Draft) {
                throw ValidationException::withMessages(['letter' => __('letters.not_draft')]);
            }

            if (! $this->access->canApproveThankYou($ceo, $letter)) {
                throw new AuthorizationException(__('letters.cannot_approve'));
            }

            $number = $this->numbers->next('thank_you_letter', 'TL');
            $issuedAt = now();
            $pdf = $this->renderer->pdf(new RenderedLetter(LetterKind::ThankYou, $letter->template_id, $letter->subject, $letter->body), $number, $issuedAt);
            $document = $this->archive->handle($letter->employee, $this->documents->typeId(LetterDocuments::THANK_YOU), "{$letter->subject} ({$number})", $pdf, $ceo);

            $letter->update([
                'number' => $number,
                'status' => ThankYouStatus::Issued,
                'approved_by_user_id' => $ceo->id,
                'issued_at' => $issuedAt,
                'employee_document_id' => $document->id,
            ]);

            ThankYouLetterIssued::dispatch($letter->id);

            return $letter;
        });
    }
}
