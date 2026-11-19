<?php

declare(strict_types=1);

namespace Modules\Letters\Actions;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Letters\Enums\ThankYouStatus;
use Modules\Letters\Models\ThankYouLetter;
use Modules\Letters\Services\LetterText;

/** Edits a DRAFT thank-you letter (subject and/or the text, plain text); cancels it when $cancel is true. */
final class UpdateThankYouDraft
{
    public function handle(ThankYouLetter $letter, ?string $subject, ?string $plainBody, bool $cancel = false): ThankYouLetter
    {
        return DB::transaction(function () use ($letter, $subject, $plainBody, $cancel): ThankYouLetter {
            $letter = ThankYouLetter::query()->lockForUpdate()->findOrFail($letter->id);

            if ($letter->status !== ThankYouStatus::Draft) {
                throw ValidationException::withMessages(['letter' => __('letters.not_draft')]);
            }

            $letter->update(array_filter([
                'subject' => $subject,
                'body' => $plainBody === null ? null : LetterText::toHtml($plainBody),
                'status' => $cancel ? ThankYouStatus::Cancelled : null,
            ], fn (mixed $value): bool => $value !== null));

            return $letter;
        });
    }
}
