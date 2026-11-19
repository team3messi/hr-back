<?php

declare(strict_types=1);

namespace Modules\Circulars\Actions;

use Illuminate\Validation\ValidationException;
use Modules\Circulars\Models\Circular;
use Modules\Circulars\Models\CircularRecipient;
use Modules\Identity\Models\User;

/** A recipient confirms receipt electronically (once; idempotent). Withdrawn circulars cannot be acknowledged. */
final class AcknowledgeCircular
{
    public function handle(Circular $circular, User $user): CircularRecipient
    {
        $recipient = CircularRecipient::query()->where('circular_id', $circular->id)->where('employee_id', $user->employee_id)->first();

        if (! $recipient instanceof CircularRecipient) {
            throw ValidationException::withMessages(['circular' => __('circulars.not_recipient')]);
        }

        if ($circular->isWithdrawn()) {
            throw ValidationException::withMessages(['circular' => __('circulars.withdrawn')]);
        }

        if ($recipient->acknowledged_at === null) {
            $recipient->update(['acknowledged_at' => now(), 'read_at' => $recipient->read_at ?? now()]);
        }

        return $recipient;
    }
}
