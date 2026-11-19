<?php

declare(strict_types=1);

namespace Modules\Attendance\Actions;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use LogicException;
use Modules\Attendance\Models\AttendancePunch;
use Modules\Attendance\Services\PunchRecorder;
use Modules\Identity\Models\User;

/**
 * Voids a punch (T5): it is never deleted, it stays visible flagged as voided with who/when/why; audited.
 * Only a valid punch of a known employee (unmatched punches belong to the linking flow). Recalculated after commit.
 */
final readonly class VoidPunch
{
    public function __construct(private PunchRecorder $recorder) {}

    public function handle(AttendancePunch $punch, User $actor, string $reason): AttendancePunch
    {
        $punch = DB::transaction(fn (): AttendancePunch => $this->void($punch, $actor, $reason));

        $this->recorder->dispatchRecalculation([
            $punch->employee_id ?? throw new LogicException('A voided punch always has an employee.') => RecordManualPunch::affectedDates(CarbonImmutable::instance($punch->punched_at)),
        ]);

        return $punch;
    }

    /** Voids under a row lock (inside the caller's transaction); 422 when it is already voided or unmatched. */
    public function void(AttendancePunch $punch, User $actor, string $reason): AttendancePunch
    {
        $locked = AttendancePunch::query()->lockForUpdate()->findOrFail($punch->id);

        if ($locked->voided_at !== null) {
            throw ValidationException::withMessages(['punch' => __('attendance_corrections.punch_already_voided')]);
        }

        if ($locked->employee_id === null) {
            throw ValidationException::withMessages(['punch' => __('attendance_corrections.punch_unmatched')]);
        }

        $locked->update([
            'voided_at' => now(),
            'voided_by_user_id' => $actor->id,
            'void_reason' => $reason,
        ]);

        return $locked;
    }
}
