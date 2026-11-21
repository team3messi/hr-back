<?php

declare(strict_types=1);

namespace Modules\Attendance\Actions;

use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Modules\Attendance\Models\AttendanceDevice;
use Modules\Attendance\Models\AttendancePunch;
use Modules\Attendance\Services\DevicePush\PunchQuarantine;
use Modules\Attendance\Services\PunchRecorder;
use Modules\Identity\Models\User;
use Modules\Shared\Enums\AuditAction;
use Modules\Shared\Services\AuditLogger;

/**
 * G-46: a second person approves a new device or its last allowed-IP change; from then on its punches apply normally.
 * Never the registrant nor the last IP changer (re-checked under the row lock). Audited (the model change + one row).
 */
final readonly class ApproveAttendanceDevice
{
    public function __construct(private AuditLogger $audit, private PunchRecorder $recorder, private PunchQuarantine $quarantine) {}

    public function handle(AttendanceDevice $device, User $approver): AttendanceDevice
    {
        /** @var array<string, list<string>> $dates */
        $dates = [];

        $approved = DB::transaction(function () use ($device, $approver, &$dates): AttendanceDevice {
            $locked = AttendanceDevice::query()->lockForUpdate()->findOrFail($device->id);

            if (! self::mayApprove($approver, $locked)) {
                throw new AuthorizationException;
            }

            if (! $locked->isApproved()) {
                $locked->update(['approval_status' => AttendanceDevice::APPROVED, 'approved_by_user_id' => $approver->id, 'approved_at' => now()]);

                // The punches held because the device was pending are released by this approval (one audit row).
                $held = AttendancePunch::query()->inQuarantine()->where('device_id', $locked->id)->where('quarantine_reason', 'device_pending')->lockForUpdate()->get();

                $released = [];
                $stillHeld = [];

                foreach ($held as $punch) {
                    // G-46 (c): approval only vouches for the DEVICE. A punch outside the H-16 window (judged at push
                    // time) keeps its own reason and waits for an explicit HR review (never the device's set-up person).
                    $pushedAt = CarbonImmutable::instance($punch->created_at ?? now());
                    $reason = $this->quarantine->reasonFor(CarbonImmutable::instance($punch->punched_at), $pushedAt);

                    if ($reason !== null) {
                        $punch->forceFill(['quarantine_reason' => $reason])->saveQuietly();
                        $stillHeld[] = $punch->id;

                        continue;
                    }

                    $released[] = $punch->id;

                    if ($punch->employee_id !== null) {
                        $dates[$punch->employee_id] = [...($dates[$punch->employee_id] ?? []), ...RecordManualPunch::affectedDates(CarbonImmutable::instance($punch->punched_at))];
                    }
                }

                if ($released !== []) {
                    AttendancePunch::query()->whereKey($released)->update(['quarantine_released_at' => now(), 'quarantine_released_by_user_id' => $approver->id]);
                }

                $this->audit->record(AuditAction::Updated, $locked, meta: [
                    'operation' => 'device_approved', 'device_id' => $locked->id,
                    'released_punch_ids' => $released, 'still_quarantined_punch_ids' => $stillHeld,
                ], actorUserId: $approver->id);
            }

            return $locked;
        });

        if ($dates !== []) {
            $this->recorder->dispatchRecalculation(array_map(fn (array $days): array => array_values(array_unique($days)), $dates));
        }

        return $approved;
    }

    /** The CEO, the Deputy or an attendance.devices holder (HR), never the person who registered / last re-pointed it. */
    public static function mayApprove(User $user, AttendanceDevice $device): bool
    {
        if (! $user->is_active || $device->isSetUpBy($user)) {
            return false;
        }

        return $user->hasRole(['ceo', 'deputy_ceo']) || $user->can('attendance.devices');
    }
}
