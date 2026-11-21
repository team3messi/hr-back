<?php

declare(strict_types=1);

namespace Modules\Calendar\Actions;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Calendar\Models\ScheduleOverride;
use Modules\Identity\Enums\Permission;
use Modules\Identity\Enums\Role;
use Modules\Identity\Models\User;
use Modules\Shared\Enums\AuditAction;
use Modules\Shared\Services\AuditLogger;

/**
 * H-31 / H-32: a second person approves a pending override covering past dates: another HR member
 * (schedules.manage), the CEO or the Deputy CEO, never its requester. It then applies (attendance is recalculated by
 * the override's model events). Audited.
 */
final readonly class ApproveScheduleOverride
{
    public function __construct(private AuditLogger $audit) {}

    public function handle(ScheduleOverride $override, User $approver): ScheduleOverride
    {
        return DB::transaction(function () use ($override, $approver): ScheduleOverride {
            $locked = ScheduleOverride::query()->lockForUpdate()->findOrFail($override->id);

            if (! self::mayApprove($approver, $locked)) {
                throw new AuthorizationException;
            }

            if (! $locked->isPending()) {
                throw ValidationException::withMessages(['override' => __('calendar.override_not_pending')]);
            }

            $locked->update(['approval_status' => ScheduleOverride::APPROVED, 'approved_by_user_id' => $approver->id, 'approved_at' => now()]);
            $this->audit->record(AuditAction::Updated, $locked, meta: ['operation' => 'override_approved'], actorUserId: $approver->id);

            return $locked->load(['schedule', 'targets.department', 'targets.employee']);
        });
    }

    public static function mayApprove(User $user, ScheduleOverride $override): bool
    {
        if (! $user->is_active || ($override->requested_by_user_id !== null && $override->requested_by_user_id === $user->id)) {
            return false;
        }

        return $user->can(Permission::SchedulesManage->value) || $user->hasRole([Role::Ceo->value, Role::DeputyCeo->value]);
    }
}
