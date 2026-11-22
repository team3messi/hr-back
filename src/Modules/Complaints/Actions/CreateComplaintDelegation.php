<?php

declare(strict_types=1);

namespace Modules\Complaints\Actions;

use Carbon\CarbonInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Complaints\Enums\ComplaintAccessAction;
use Modules\Complaints\Enums\ComplaintChannel;
use Modules\Complaints\Models\ComplaintDelegation;
use Modules\Complaints\Services\ComplaintAccessLogger;
use Modules\Complaints\Services\ComplaintVisibilityService;
use Modules\Identity\Enums\Role;
use Modules\Identity\Models\User;

/**
 * §13.2-4: a CEO records a delegate for the CEO channel (owner delegations were removed in Phase 9), never the
 * Deputy CEO (V20); the delegate never covers complaints against the CEO or the Deputy CEO. Only the delegator personally (HR's delegations never apply). The delegate handles that channel's complaints while
 * active (except those where they are a party). One active delegation per delegator and channel at a time.
 */
final class CreateComplaintDelegation
{
    public function __construct(private ComplaintAccessLogger $log) {}

    public function handle(User $delegator, ComplaintChannel $channel, User $delegate, CarbonInterface $startsOn, CarbonInterface $endsOn, ?string $reason = null): ComplaintDelegation
    {
        if ($channel !== ComplaintChannel::Ceo) {
            throw ValidationException::withMessages(['channel' => __('complaints.delegation_channel')]);
        }

        if (! $delegator->hasRole(Role::Ceo->value)) {
            throw new AuthorizationException(__('complaints.not_allowed'));
        }

        if ($delegate->id === $delegator->id || ! $delegate->is_active) {
            throw ValidationException::withMessages(['delegate_user_id' => __('complaints.delegate_invalid')]);
        }

        // V20: the Deputy CEO is the other executive seat: a delegation to them would merge the two seats.
        if ($delegate->hasRole(Role::DeputyCeo->value)) {
            throw ValidationException::withMessages(['delegate_user_id' => __('complaints.delegate_deputy')]);
        }

        // The delegate reads very confidential complaints, which never go to Administration & HR (PDF §5): the delegate
        // needs an employee record (so the party exclusion can apply) and sits outside Administration & HR.
        if (! ComplaintVisibilityService::eligibleCeoDelegate($delegate)) {
            throw ValidationException::withMessages(['delegate_user_id' => __('complaints.delegate_hr')]);
        }

        if ($startsOn->toDateString() < now()->toDateString() || $endsOn->lessThan($startsOn)) {
            throw ValidationException::withMessages(['starts_on' => __('complaints.delegation_dates')]);
        }

        return DB::transaction(function () use ($delegator, $channel, $delegate, $startsOn, $endsOn, $reason): ComplaintDelegation {
            User::query()->whereKey($delegator->id)->lockForUpdate()->first();

            $overlaps = ComplaintDelegation::query()
                ->where('delegator_user_id', $delegator->id)
                ->where('channel', $channel->value)
                ->whereDoesntHave('revocation')
                ->whereDate('starts_on', '<=', $endsOn->toDateString())
                ->whereDate('ends_on', '>=', $startsOn->toDateString())
                ->exists();

            if ($overlaps) {
                throw ValidationException::withMessages(['starts_on' => __('complaints.delegation_overlap')]);
            }

            $delegation = ComplaintDelegation::query()->create([
                'channel' => $channel,
                'delegator_user_id' => $delegator->id,
                'delegate_user_id' => $delegate->id,
                'starts_on' => $startsOn->toDateString(),
                'ends_on' => $endsOn->toDateString(),
                'reason' => $reason,
            ])->load(['delegator', 'delegate', 'revocation']);

            $this->log->recordDelegation($delegation, $delegator, ComplaintAccessAction::DelegationGranted);

            return $delegation;
        });
    }
}
