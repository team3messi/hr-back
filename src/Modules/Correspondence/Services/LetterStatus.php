<?php

declare(strict_types=1);

namespace Modules\Correspondence\Services;

use Modules\Correspondence\Enums\CorrespondenceStatus;
use Modules\Correspondence\Models\Correspondence;
use Modules\Correspondence\Models\CorrespondenceStatusEvent;
use Modules\Identity\Models\User;

/** Moves a LOCKED letter to a status and records the history event (callers audit and hold the transaction). */
final readonly class LetterStatus
{
    public function move(Correspondence $letter, CorrespondenceStatus $to, User $actor): void
    {
        $from = $letter->status;
        $letter->forceFill([
            'status' => $to,
            'closed_at' => $to === CorrespondenceStatus::Closed ? now() : null,
        ])->save();

        CorrespondenceStatusEvent::query()->create([
            'correspondence_id' => $letter->id, 'from_status' => $from->value, 'to_status' => $to->value,
            'actor_user_id' => $actor->id, 'occurred_at' => now(),
        ]);
    }
}
