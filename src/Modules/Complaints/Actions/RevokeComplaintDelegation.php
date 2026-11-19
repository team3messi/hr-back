<?php

declare(strict_types=1);

namespace Modules\Complaints\Actions;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Complaints\Models\ComplaintDelegation;
use Modules\Identity\Models\User;

/** Only the delegator revokes; the delegate loses access at once (their past reads stay logged). */
final class RevokeComplaintDelegation
{
    public function handle(ComplaintDelegation $delegation, User $actor): ComplaintDelegation
    {
        return DB::transaction(function () use ($delegation, $actor): ComplaintDelegation {
            $delegation = ComplaintDelegation::query()->lockForUpdate()->findOrFail($delegation->id);

            if ($delegation->delegator_user_id !== $actor->id) {
                throw new AuthorizationException(__('complaints.not_allowed'));
            }

            if ($delegation->revoked_at !== null || $delegation->ends_on->toDateString() < now()->toDateString()) {
                throw ValidationException::withMessages(['delegation' => __('complaints.delegation_not_revocable')]);
            }

            $delegation->forceFill(['revoked_at' => now(), 'revoked_by_user_id' => $actor->id])->save();

            return $delegation->load(['delegator', 'delegate']);
        });
    }
}
