<?php

declare(strict_types=1);

namespace Modules\Complaints\Actions;

use Carbon\CarbonInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Complaints\Enums\ComplaintChannel;
use Modules\Complaints\Models\ComplaintDelegation;
use Modules\Identity\Enums\Role;
use Modules\Identity\Models\User;

/**
 * §13.2-4 / §13.2-8: a CEO records a delegate for the CEO channel, an owner for the owner channel. Only the
 * delegator personally (HR's delegations never apply). The delegate handles that channel's complaints while
 * active (except those where they are a party). One active delegation per delegator and channel at a time.
 */
final class CreateComplaintDelegation
{
    public function handle(User $delegator, ComplaintChannel $channel, User $delegate, CarbonInterface $startsOn, CarbonInterface $endsOn, ?string $reason = null): ComplaintDelegation
    {
        $role = match ($channel) {
            ComplaintChannel::Ceo => Role::Ceo,
            ComplaintChannel::Owner => Role::Owner,
            default => throw ValidationException::withMessages(['channel' => __('complaints.delegation_channel')]),
        };

        if (! $delegator->hasRole($role->value)) {
            throw new AuthorizationException(__('complaints.not_allowed'));
        }

        if ($delegate->id === $delegator->id || ! $delegate->is_active) {
            throw ValidationException::withMessages(['delegate_user_id' => __('complaints.delegate_invalid')]);
        }

        if ($startsOn->toDateString() < now()->toDateString() || $endsOn->lessThan($startsOn)) {
            throw ValidationException::withMessages(['starts_on' => __('complaints.delegation_dates')]);
        }

        return DB::transaction(function () use ($delegator, $channel, $delegate, $startsOn, $endsOn, $reason): ComplaintDelegation {
            User::query()->whereKey($delegator->id)->lockForUpdate()->first();

            $overlaps = ComplaintDelegation::query()
                ->where('delegator_user_id', $delegator->id)
                ->where('channel', $channel->value)
                ->whereNull('revoked_at')
                ->whereDate('starts_on', '<=', $endsOn->toDateString())
                ->whereDate('ends_on', '>=', $startsOn->toDateString())
                ->exists();

            if ($overlaps) {
                throw ValidationException::withMessages(['starts_on' => __('complaints.delegation_overlap')]);
            }

            return ComplaintDelegation::query()->create([
                'channel' => $channel,
                'delegator_user_id' => $delegator->id,
                'delegate_user_id' => $delegate->id,
                'starts_on' => $startsOn->toDateString(),
                'ends_on' => $endsOn->toDateString(),
                'reason' => $reason,
            ])->load(['delegator', 'delegate']);
        });
    }
}
