<?php

declare(strict_types=1);

namespace Modules\Calendar\Actions;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Calendar\Events\ScheduleOverridePending;
use Modules\Calendar\Models\ScheduleOverride;
use Modules\Calendar\Services\OverrideWorkdayStart;
use Modules\Identity\Models\User;
use Modules\Shared\Enums\AuditAction;
use Modules\Shared\Services\AuditLogger;

/** Deletes an override; its targets are removed by the database (cascade). */
/**
 * Deletes an override. H-32 / H-33 (owner): deleting an applied override that covers a past date, or today after any
 * target's workday started, waits for a second person (it keeps applying meanwhile); a future-only one goes at once.
 */
final readonly class DeleteScheduleOverride
{
    public function __construct(private OverrideWorkdayStart $start, private AuditLogger $audit) {}

    /** @return ScheduleOverride|null the override with its pending deletion, or null when deleted at once */
    public function handle(ScheduleOverride $override, ?User $actor = null): ?ScheduleOverride
    {
        return DB::transaction(function () use ($override, $actor): ?ScheduleOverride {
            $locked = ScheduleOverride::query()->lockForUpdate()->findOrFail($override->id);

            if ($locked->isDeletionPending()) {
                throw ValidationException::withMessages(['override' => __('calendar.override_deletion_pending')]);
            }

            if ($locked->hasPendingChanges()) {
                throw ValidationException::withMessages(['override' => __('calendar.override_changes_pending')]);
            }

            // A pending (never applied) override never touched worked hours: it goes at once.
            if ($locked->isPending() || ! $this->start->touchesWorkedHours($locked)) {
                $locked->delete();

                return null;
            }

            $locked->forceFill(['deletion_requested_by_user_id' => $actor?->id, 'deletion_requested_at' => now()])->save();
            $this->audit->record(AuditAction::Updated, $locked, meta: ['operation' => 'override_deletion_requested'], actorUserId: $actor?->id);
            ScheduleOverridePending::dispatch($locked->id, ScheduleOverridePending::DELETION, $actor?->id);

            return $locked->load(['schedule', 'targets.department', 'targets.employee']);
        });
    }
}
