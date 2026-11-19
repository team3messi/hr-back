<?php

declare(strict_types=1);

namespace Modules\Attendance\Actions;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Attendance\Enums\PunchSource;
use Modules\Attendance\Models\AttendancePunch;
use Modules\Attendance\Services\PunchRecorder;
use Modules\Employees\Models\Employee;
use Modules\Identity\Models\User;

/**
 * HR adds a punch for an employee (T5): source manual, required reason, never in the future, audited (the punch
 * model is Auditable). Allowed for any employee, terminated included (record keeping). The affected dates are
 * recalculated after commit.
 */
final readonly class RecordManualPunch
{
    public function __construct(private PunchRecorder $recorder) {}

    public function handle(User $actor, Employee $employee, CarbonImmutable $punchedAt, string $reason): AttendancePunch
    {
        $punch = DB::transaction(fn (): AttendancePunch => $this->create($actor, $employee, $punchedAt, $reason));

        $this->recorder->dispatchRecalculation([$employee->id => self::affectedDates($punchedAt)]);

        return $punch;
    }

    /** Creates the manual punch (inside the caller's transaction). */
    public function create(User $actor, Employee $employee, CarbonImmutable $punchedAt, string $reason, ?string $correctionId = null): AttendancePunch
    {
        if ($punchedAt->isFuture()) {
            throw ValidationException::withMessages(['punched_at' => __('attendance_corrections.punch_in_future')]);
        }

        return AttendancePunch::query()->create([
            'employee_id' => $employee->id,
            'fingerprint_id' => $employee->fingerprint_id,
            'punched_at' => $punchedAt,
            'source' => $correctionId === null ? PunchSource::Manual : PunchSource::Correction,
            'fingerprint_correction_id' => $correctionId,
            'reason' => $reason,
            'created_by_user_id' => $actor->id,
        ]);
    }

    /**
     * A punch can belong to its own date or, for a night shift, to the previous day (A4), so both are recalculated.
     *
     * @return list<string>
     */
    public static function affectedDates(CarbonImmutable $punchedAt): array
    {
        return [$punchedAt->toDateString(), $punchedAt->subDay()->toDateString()];
    }
}
