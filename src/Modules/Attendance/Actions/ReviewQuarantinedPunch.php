<?php

declare(strict_types=1);

namespace Modules\Attendance\Actions;

use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Attendance\Models\AttendanceDevice;
use Modules\Attendance\Models\AttendancePunch;
use Modules\Attendance\Services\PunchRecorder;
use Modules\Identity\Enums\Permission;
use Modules\Identity\Models\User;
use Modules\Shared\Services\OwnRecordGuard;

/**
 * Security audit G-04: HR decides a quarantined device punch: RELEASE it (it then counts and the day is recalculated;
 * an unmatched one goes to the unmatched list) or VOID it (kept, never applied). Never on one's own punch (H-04).
 * Audited through the model.
 */
final readonly class ReviewQuarantinedPunch
{
    public function __construct(private PunchRecorder $recorder) {}

    public function handle(AttendancePunch $punch, User $actor, bool $release, string $reason): AttendancePunch
    {
        $punch = DB::transaction(function () use ($punch, $actor, $release, $reason): AttendancePunch {
            $locked = AttendancePunch::query()->lockForUpdate()->findOrFail($punch->id);

            if (! $locked->isInQuarantine()) {
                throw ValidationException::withMessages(['punch' => __('attendance_devices.punch_not_quarantined')]);
            }

            if ($locked->employee_id !== null && ! OwnRecordGuard::mayActOn($actor, $locked->employee_id, Permission::AttendanceManage)) {
                throw new AuthorizationException;
            }

            // G-46: whoever set the device up never releases (or voids) its punches.
            $device = $locked->device_id === null ? null : AttendanceDevice::query()->find($locked->device_id);

            if ($device instanceof AttendanceDevice && $device->isSetUpBy($actor)) {
                throw new AuthorizationException;
            }

            // G-46: a punch held because its device awaits approval is released only by APPROVING the device.
            if ($release && $locked->quarantine_reason === 'device_pending') {
                throw ValidationException::withMessages(['punch' => __('attendance_devices.release_by_approving_device')]);
            }

            $locked->update($release
                ? ['quarantine_released_at' => now(), 'quarantine_released_by_user_id' => $actor->id, 'reason' => $reason]
                : ['voided_at' => now(), 'voided_by_user_id' => $actor->id, 'void_reason' => $reason]);

            return $locked;
        });

        if ($release && $punch->employee_id !== null) {
            $this->recorder->dispatchRecalculation([
                $punch->employee_id => RecordManualPunch::affectedDates(CarbonImmutable::instance($punch->punched_at)),
            ]);
        }

        return $punch;
    }
}
