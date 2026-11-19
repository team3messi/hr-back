<?php

declare(strict_types=1);

namespace Modules\Letters\Actions;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Identity\Models\User;
use Modules\Letters\Enums\ThankYouStatus;
use Modules\Letters\Models\ThankYouLetter;

/** G3: the employee acknowledges an issued thank-you letter, once. */
final class AcknowledgeThankYouLetter
{
    public function handle(ThankYouLetter $letter, User $employee): ThankYouLetter
    {
        return DB::transaction(function () use ($letter, $employee): ThankYouLetter {
            $letter = ThankYouLetter::query()->lockForUpdate()->findOrFail($letter->id);

            if ($letter->status !== ThankYouStatus::Issued || $letter->acknowledged_at !== null) {
                throw ValidationException::withMessages(['letter' => __('letters.cannot_acknowledge')]);
            }

            $letter->update(['acknowledged_at' => now(), 'acknowledged_by_user_id' => $employee->id]);

            return $letter;
        });
    }
}
