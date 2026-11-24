<?php

declare(strict_types=1);

namespace Modules\Calendar\Actions;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Calendar\Events\ScheduleOverrideDecided;
use Modules\Calendar\Models\ScheduleOverride;
use Modules\Clearance\Enums\ClearanceItemKind;
use Modules\Clearance\Services\ClearanceItems;
use Modules\Identity\Enums\Permission;
use Modules\Identity\Enums\Role;
use Modules\Identity\Models\User;
use Modules\Shared\Enums\AuditAction;
use Modules\Shared\Services\AuditLogger;

/**
 * Owner decision 2026-11-22: REJECT (an approver per mayApprove, never the requester; a note) or WITHDRAW (the requester
 * only) what waits for a second person. Only the pending part is discarded: a never-applied pending override is deleted
 * (the audit row is the trace); a proposed edit is cleared and a deletion request cancelled (the applied version stays).
 */
final readonly class DiscardPendingScheduleOverride
{
    public const string REJECT = 'reject';

    public const string WITHDRAW = 'withdraw';

    public function __construct(private AuditLogger $audit, private ClearanceItems $clearance) {}

    /** @return ScheduleOverride|null the override (applied version), or null when a pending create was deleted */
    public function handle(ScheduleOverride $override, User $user, string $mode, ?string $note = null): ?ScheduleOverride
    {
        return DB::transaction(function () use ($override, $user, $mode, $note): ?ScheduleOverride {
            $locked = ScheduleOverride::query()->lockForUpdate()->findOrFail($override->id);

            // M-1: someone who could act in NO state learns nothing about the pending state (403 whatever it is).
            if (! self::mayEverAct($user, $locked)) {
                throw new AuthorizationException;
            }

            if (! ApproveScheduleOverride::hasPendingPart($locked)) {
                throw ValidationException::withMessages(['override' => __('calendar.override_not_pending')]);
            }

            if (! self::may($user, $locked, $mode)) {
                throw new AuthorizationException;
            }

            return $this->discard($locked, $user, $mode, $note);
        });
    }

    /**
     * Q-CL2 (owner): the requester was terminated: what they asked for and still waits is withdrawn by the system.
     *
     * @return list<string> the ids of the overrides touched
     */
    public function forTermination(User $requester, string $employeeId): array
    {
        $ids = ScheduleOverride::query()
            ->where(fn ($q) => $q
                ->where(fn ($create) => $create->where('approval_status', ScheduleOverride::PENDING)->whereNull('pending_changes_requested_at')->whereNull('deletion_requested_at')->where('requested_by_user_id', $requester->id))
                ->orWhere('pending_changes_requested_by_user_id', $requester->id)
                ->orWhere('deletion_requested_by_user_id', $requester->id))
            ->pluck('id')->all();

        foreach ($ids as $id) {
            DB::transaction(function () use ($id, $employeeId): void {
                $locked = ScheduleOverride::query()->lockForUpdate()->find($id);

                if ($locked instanceof ScheduleOverride && ApproveScheduleOverride::hasPendingPart($locked)) {
                    $this->discard($locked, null, self::WITHDRAW, __('calendar.override_withdrawn_terminated'));
                    $this->clearance->recordDone($employeeId, ClearanceItemKind::ScheduleOverride, $locked); // Q-CL2 (joins this transaction)
                }
            });
        }

        return array_values(array_filter($ids, is_string(...)));
    }

    private function discard(ScheduleOverride $locked, ?User $user, string $mode, ?string $note): ?ScheduleOverride
    {
        $kind = match (true) {
            $locked->isDeletionPending() => 'deletion',
            $locked->hasPendingChanges() => 'edit',
            default => 'create',
        };
        $requester = ApproveScheduleOverride::requesterOf($locked);
        $pending = ApproveScheduleOverride::pendingKind($locked); // read before the pending part is cleared
        $meta = ['operation' => $mode === self::REJECT ? 'override_rejected' : 'override_withdrawn', 'kind' => $kind, 'note' => $note, 'requested_by_user_id' => $requester];
        $decided = fn (bool $stillExists) => ScheduleOverrideDecided::dispatch(
            $locked->id, $stillExists, $mode === self::REJECT ? ScheduleOverrideDecided::REJECTED : ScheduleOverrideDecided::WITHDRAWN,
            $pending, $requester, $user?->id, $locked->name_ar, $locked->name_en, $note,
        );

        if ($kind === 'create') {
            $this->audit->record(AuditAction::Deleted, $locked, meta: $meta, actorUserId: $user?->id);
            $locked->delete();
            $decided(false);

            return null;
        }

        $locked->forceFill($kind === 'deletion'
            ? ['deletion_requested_by_user_id' => null, 'deletion_requested_at' => null]
            : ['pending_changes' => null, 'pending_changes_requested_by_user_id' => null, 'pending_changes_requested_at' => null])->save();
        $this->audit->record(AuditAction::Updated, $locked, meta: $meta, actorUserId: $user?->id);
        $decided(true);

        return $locked->load(['schedule', 'targets.department', 'targets.employee']);
    }

    /**
     * Could the user reject or withdraw on this row in SOME state? schedules.manage holders, the CEO / Deputy, and anyone
     * who requested a part of it (they may see its pending state anyway). Everyone else gets 403 before any 422.
     */
    public static function mayEverAct(User $user, ScheduleOverride $override): bool
    {
        if (! $user->is_active) {
            return false;
        }

        $requesters = array_filter([$override->requested_by_user_id, $override->pending_changes_requested_by_user_id, $override->deletion_requested_by_user_id]);

        return in_array($user->id, $requesters, true)
            || $user->can(Permission::SchedulesManage->value)
            || $user->hasRole([Role::Ceo->value, Role::DeputyCeo->value]);
    }

    /** Rights only (whether something waits is checked separately: 422). */
    public static function may(User $user, ScheduleOverride $override, string $mode): bool
    {
        if ($mode === self::REJECT) {
            return ApproveScheduleOverride::mayApprove($user, $override);
        }

        $requester = ApproveScheduleOverride::requesterOf($override);

        return $user->is_active && $requester !== null && $requester === $user->id;
    }
}
