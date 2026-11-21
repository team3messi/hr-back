<?php

declare(strict_types=1);

namespace Modules\Attendance\Actions;

use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Modules\Attendance\Models\AttendanceDevice;
use Modules\Attendance\Models\AttendancePunch;
use Modules\Attendance\Services\PunchRecorder;
use Modules\Identity\Enums\Permission;
use Modules\Identity\Models\User;
use Modules\Shared\Enums\AuditAction;
use Modules\Shared\Services\AuditLogger;
use Modules\Shared\Services\OwnRecordGuard;

/**
 * H-16 (owner): a device that was offline pushes its buffered punches late, so they land in quarantine together. HR
 * releases such a batch from ONE device in one action (optionally narrowed by a punch-time range or explicit ids).
 * Punches the actor may not act on (their OWN, H-04) are skipped and reported. Audited as ONE batch event with the ids;
 * released punches then count and their days are recalculated like any punch.
 */
final readonly class BulkReleaseQuarantinedPunches
{
    public function __construct(
        private PunchRecorder $recorder,
        private AuditLogger $audit,
    ) {}

    /**
     * @param  list<string>|null  $punchIds
     * @return array{released: list<string>, skipped_own: list<string>}
     */
    public function handle(AttendanceDevice $device, User $actor, string $reason, ?CarbonImmutable $from, ?CarbonImmutable $to, ?array $punchIds): array
    {
        // G-46: whoever set the device up never releases its punches.
        if ($device->isSetUpBy($actor)) {
            throw new AuthorizationException;
        }

        [$released, $skipped, $dates] = DB::transaction(function () use ($device, $actor, $reason, $from, $to, $punchIds): array {
            $punches = AttendancePunch::query()
                ->inQuarantine()
                // G-46: 'device_pending' punches are released only by approving the device.
                ->where(fn ($q) => $q->whereNull('quarantine_reason')->orWhere('quarantine_reason', '!=', 'device_pending'))
                ->where('device_id', $device->id)
                ->when($from !== null, fn ($q) => $q->where('punched_at', '>=', $from?->startOfDay()))
                ->when($to !== null, fn ($q) => $q->where('punched_at', '<', $to?->addDay()->startOfDay()))
                ->when($punchIds !== null, fn ($q) => $q->whereKey($punchIds ?? []))
                ->orderBy('punched_at')
                ->lockForUpdate()
                ->get();

            $released = [];
            $skipped = [];
            /** @var array<string, list<string>> $dates */
            $dates = [];

            foreach ($punches as $punch) {
                if ($punch->employee_id !== null && ! OwnRecordGuard::mayActOn($actor, $punch->employee_id, Permission::AttendanceManage)) {
                    $skipped[] = $punch->id;

                    continue;
                }

                $released[] = $punch->id;

                if ($punch->employee_id !== null) {
                    $dates[$punch->employee_id] = [...($dates[$punch->employee_id] ?? []), ...RecordManualPunch::affectedDates(CarbonImmutable::instance($punch->punched_at))];
                }
            }

            if ($released !== []) {
                // One batch: a query update (no per-row audit), then ONE audit row listing every id.
                AttendancePunch::query()->whereKey($released)->update([
                    'quarantine_released_at' => now(),
                    'quarantine_released_by_user_id' => $actor->id,
                    'reason' => $reason,
                ]);

                $this->audit->record(AuditAction::Updated, $device, meta: [
                    'operation' => 'quarantine_bulk_release',
                    'released_punch_ids' => $released,
                    'skipped_own_punch_ids' => $skipped,
                    'reason' => $reason,
                ], actorUserId: $actor->id);
            }

            return [$released, $skipped, $dates];
        });

        if ($dates !== []) {
            $this->recorder->dispatchRecalculation(array_map(fn (array $days): array => array_values(array_unique($days)), $dates));
        }

        return ['released' => $released, 'skipped_own' => $skipped];
    }
}
