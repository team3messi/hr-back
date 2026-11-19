<?php

declare(strict_types=1);

namespace Modules\Circulars\Actions;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Circulars\Events\CircularWithdrawn;
use Modules\Circulars\Models\Circular;
use Modules\Identity\Models\User;

/** Withdraws a circular (decision #15): reason required, audited, recipients notified; it is never edited. */
final class WithdrawCircular
{
    public function handle(Circular $circular, User $user, string $reason): Circular
    {
        return DB::transaction(function () use ($circular, $user, $reason): Circular {
            $locked = Circular::query()->lockForUpdate()->findOrFail($circular->id);

            if ($locked->isWithdrawn()) {
                throw ValidationException::withMessages(['circular' => __('circulars.withdrawn')]);
            }

            $locked->update(['withdrawn_at' => now(), 'withdrawn_by_user_id' => $user->id, 'withdraw_reason' => $reason]);
            CircularWithdrawn::dispatch($locked->id);

            return $locked;
        });
    }
}
