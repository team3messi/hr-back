<?php

declare(strict_types=1);

namespace Modules\Identity\Actions;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Modules\Identity\Enums\PasswordResetRequestStatus;
use Modules\Identity\Enums\Role;
use Modules\Identity\Models\PasswordResetRequest;
use Modules\Identity\Models\User;

/** H-01: the CEO / Deputy CEO see every request, others only their own; never a request about the viewer. */
final class ListPasswordResetRequests
{
    /** @return LengthAwarePaginator<int, PasswordResetRequest> */
    public function handle(User $viewer, ?PasswordResetRequestStatus $status, int $perPage): LengthAwarePaginator
    {
        $executive = $viewer->hasRole([Role::Ceo->value, Role::DeputyCeo->value]);

        return PasswordResetRequest::query()
            ->with(['user', 'requestedBy'])
            ->where('user_id', '!=', $viewer->id)
            ->when(! $executive, fn ($q) => $q->where('requested_by_user_id', $viewer->id))
            ->when($status !== null, fn ($q) => $q->where('status', $status))
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate($perPage);
    }
}
