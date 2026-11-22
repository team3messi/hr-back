<?php

declare(strict_types=1);

namespace Modules\Calendar\Actions;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Modules\Calendar\Models\ScheduleOverride;
use Modules\Identity\Models\User;

final class ListScheduleOverrides
{
    /** @return LengthAwarePaginator<int, ScheduleOverride> */
    public function handle(?string $activeOn, int $perPage, ?User $approvalQueueFor = null): LengthAwarePaginator
    {
        $query = ScheduleOverride::query()->with(['schedule', 'targets.department', 'targets.employee']);

        // CEO / Deputy queue: only what waits for THEIR approval (never their own request). Same rule as mayApprove().
        if ($approvalQueueFor !== null) {
            $me = $approvalQueueFor->id;
            $query->where(fn (Builder $q) => $q
                ->where(fn (Builder $deletion) => $deletion->whereNotNull('deletion_requested_at')
                    ->where(fn (Builder $by) => $by->whereNull('deletion_requested_by_user_id')->orWhere('deletion_requested_by_user_id', '!=', $me)))
                ->orWhere(fn (Builder $changes) => $changes->whereNull('deletion_requested_at')->whereNotNull('pending_changes_requested_at')
                    ->where(fn (Builder $by) => $by->whereNull('pending_changes_requested_by_user_id')->orWhere('pending_changes_requested_by_user_id', '!=', $me)))
                ->orWhere(fn (Builder $pending) => $pending->whereNull('deletion_requested_at')->whereNull('pending_changes_requested_at')->where('approval_status', ScheduleOverride::PENDING)
                    ->where(fn (Builder $by) => $by->whereNull('requested_by_user_id')->orWhere('requested_by_user_id', '!=', $me))));
        }

        if ($activeOn !== null) {
            $query->activeOn($activeOn);
        }

        return $query->orderByDesc('starts_on')->paginate($perPage);
    }
}
