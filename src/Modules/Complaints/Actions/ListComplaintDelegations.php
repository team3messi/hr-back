<?php

declare(strict_types=1);

namespace Modules\Complaints\Actions;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Modules\Complaints\Models\ComplaintDelegation;
use Modules\Identity\Models\User;

/** The complaint delegations where the user is the delegator or the delegate (nobody else ever sees them). */
final class ListComplaintDelegations
{
    /** @return LengthAwarePaginator<int, ComplaintDelegation> */
    public function handle(User $user, int $perPage): LengthAwarePaginator
    {
        return ComplaintDelegation::query()
            ->where(fn ($query) => $query->where('delegator_user_id', $user->id)->orWhere('delegate_user_id', $user->id))
            ->with(['delegator', 'delegate', 'revocation'])
            ->orderByDesc('starts_on')
            ->orderByDesc('id')
            ->paginate($perPage);
    }
}
