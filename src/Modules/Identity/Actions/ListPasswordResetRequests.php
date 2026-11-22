<?php

declare(strict_types=1);

namespace Modules\Identity\Actions;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Modules\Identity\Enums\PasswordResetRequestStatus;
use Modules\Identity\Enums\Role;
use Modules\Identity\Models\PasswordResetRequest;
use Modules\Identity\Models\User;
use Modules\Identity\Services\PasswordResetApproval;

/** H-01: the CEO / Deputy CEO see every request, others only their own; never a request about the viewer. */
final class ListPasswordResetRequests
{
    /** @return LengthAwarePaginator<int, PasswordResetRequest> */
    public function handle(User $viewer, ?PasswordResetRequestStatus $status, int $perPage): LengthAwarePaginator
    {
        $executive = $viewer->hasRole([Role::Ceo->value, Role::DeputyCeo->value]);

        return PasswordResetRequest::query()
            ->with(['user.roles', 'user.employee', 'requestedBy'])
            ->where('user_id', '!=', $viewer->id)
            // M-1: a seat holder accused in an open complaint of the account's employee never sees the request.
            ->when($executive, fn ($q) => $q->where(fn ($visible) => $visible
                ->where('requested_by_user_id', $viewer->id)
                ->orWhereNotIn('user_id', $this->hiddenAccountsFor($viewer))))
            ->when(! $executive, fn ($q) => $q->where('requested_by_user_id', $viewer->id))
            ->when($status !== null, fn ($q) => $q->where('status', $status))
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate($perPage);
    }

    /**
     * Accounts whose requests are hidden from $viewer: those of employees with an open complaint naming $viewer as a
     * party (one live check per account that has a request: few rows at this scale).
     *
     * @return list<string>
     */
    private function hiddenAccountsFor(User $viewer): array
    {
        $accounts = User::query()->with('employee')
            ->whereIn('id', PasswordResetRequest::query()->select('user_id')->distinct())
            ->whereNotNull('employee_id')
            ->get();

        return array_values($accounts
            ->filter(fn (User $account): bool => PasswordResetApproval::hiddenFromParty($viewer, $account))
            ->map(fn (User $account): string => $account->id)
            ->all());
    }
}
