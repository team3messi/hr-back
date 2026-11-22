<?php

declare(strict_types=1);

namespace Modules\Complaints\Actions;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Complaints\Enums\ComplaintAccessAction;
use Modules\Complaints\Models\ComplaintDelegation;
use Modules\Complaints\Services\ComplaintAccessLogger;
use Modules\Identity\Models\User;

/** Only the delegator revokes; the delegate loses access at once (their past reads stay logged). */
final class RevokeComplaintDelegation
{
    public function __construct(private ComplaintAccessLogger $log) {}

    public function handle(ComplaintDelegation $delegation, User $actor): ComplaintDelegation
    {
        return DB::transaction(function () use ($delegation, $actor): ComplaintDelegation {
            $delegation = ComplaintDelegation::query()->lockForUpdate()->findOrFail($delegation->id);

            if ($delegation->delegator_user_id !== $actor->id) {
                throw new AuthorizationException(__('complaints.not_allowed'));
            }

            if ($delegation->revocation()->exists() || $delegation->ends_on->toDateString() < now()->toDateString()) {
                throw ValidationException::withMessages(['delegation' => __('complaints.delegation_not_revocable')]);
            }

            // G-19: append-only. The grant never changes; the revocation is a new row.
            $delegation->revocation()->create([
                'kind' => ComplaintDelegation::KIND_REVOCATION,
                'channel' => $delegation->channel,
                'delegator_user_id' => $delegation->delegator_user_id,
                'delegate_user_id' => $delegation->delegate_user_id,
                'starts_on' => $delegation->starts_on->toDateString(),
                'ends_on' => $delegation->ends_on->toDateString(),
                'revoked_at' => now(),
                'revoked_by_user_id' => $actor->id,
            ]);

            $this->log->recordDelegation($delegation, $actor, ComplaintAccessAction::DelegationRevoked);

            return $delegation->load(['delegator', 'delegate', 'revocation']);
        });
    }
}
