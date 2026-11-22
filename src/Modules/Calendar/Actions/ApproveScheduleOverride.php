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
    public function __construct(private AuditLogger $audit, private SaveScheduleOverride $save) {}

    public function handle(ScheduleOverride $override, User $approver): ScheduleOverride
    {
        return DB::transaction(function () use ($override, $approver): ScheduleOverride {
            $locked = ScheduleOverride::query()->lockForUpdate()->findOrFail($override->id);

            if (! self::mayApprove($approver, $locked)) {
                throw new AuthorizationException;
            }

            if ($locked->isDeletionPending()) {
                // H-32 delete: the second person confirms the deletion.
                $this->audit->record(AuditAction::Deleted, $locked, meta: ['operation' => 'override_deletion_approved', 'requested_by_user_id' => $locked->deletion_requested_by_user_id], actorUserId: $approver->id);
                $locked->load(['schedule', 'targets.department', 'targets.employee']);
                $locked->delete();

                return $locked;
            }

            if ($locked->hasPendingChanges()) {
                return $this->save->applyPendingChanges($locked, $approver); // H-32 edit
            }

            if (! $locked->isPending()) {
                throw ValidationException::withMessages(['override' => __('calendar.override_not_pending')]);
            }

            $locked->update(['approval_status' => ScheduleOverride::APPROVED, 'approved_by_user_id' => $approver->id, 'approved_at' => now()]);
            $this->audit->record(AuditAction::Updated, $locked, meta: ['operation' => 'override_approved'], actorUserId: $approver->id);

            return $locked->load(['schedule', 'targets.department', 'targets.employee']);
        });
    }

    /** Who asked for what waits: a deletion, an edit proposal, or the override itself (pending create / edit). */
    public static function requesterOf(ScheduleOverride $override): ?string
    {
        return match (true) {
            $override->isDeletionPending() => $override->deletion_requested_by_user_id,
            $override->hasPendingChanges() => $override->pending_changes_requested_by_user_id,
            default => $override->requested_by_user_id,
        };
    }

    /** Something waits for a second person (a pending create / edit, a proposed edit, or a deletion). */
    public static function hasPendingPart(ScheduleOverride $override): bool
    {
        return $override->isPending() || $override->hasPendingChanges() || $override->isDeletionPending();
    }

    public static function mayApprove(User $user, ScheduleOverride $override): bool
    {
        // Never the person who asked: the creator / editor of a pending override, or the requester of a pending deletion.
        $requester = self::requesterOf($override);

        if (! $user->is_active || ($requester !== null && $requester === $user->id)) {
            return false;
        }

        return $user->can(Permission::SchedulesManage->value) || $user->hasRole([Role::Ceo->value, Role::DeputyCeo->value]);
    }
}
