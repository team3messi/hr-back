<?php

declare(strict_types=1);

namespace Modules\Attendance\Actions;

use Carbon\CarbonImmutable;
use LogicException;
use Modules\Attendance\Models\AttendancePunch;
use Modules\Attendance\Models\FingerprintCorrection;
use Modules\Attendance\Services\PunchRecorder;
use Modules\Calendar\Services\ResolvedSchedule;
use Modules\Calendar\Services\WorkCalendar;
use Modules\Calendar\Services\WorkingHours;
use Modules\Identity\Models\User;

/**
 * Applies an APPROVED fingerprint correction (T7, Q2), inside the engine's final-approval transaction:
 *  1. re-checks what may have changed since the submission (employee active, approved leave), 422 → rollback;
 *  2. voids the punches the correction supersedes, but ONLY within the day's own shift window
 *     [scheduled start − 4 h, scheduled end + 4 h] (so a night shift never touches the previous night's
 *     check-out): with a requested check-in, those before it; with a requested check-out, those after it.
 *     The punches are locked FOR UPDATE; ones voided meanwhile by HR are simply skipped;
 *  3. adds the corrected punch(es): source correction, linked to the correction, with its reason;
 *  4. asks for the day to be recalculated (dispatched after commit).
 * The originals are never deleted: voided punches stay visible, flagged.
 */
final readonly class ApplyFingerprintCorrection
{
    public function __construct(
        private CheckCorrectionRequest $check,
        private VoidPunch $void,
        private RecordManualPunch $record,
        private PunchRecorder $recorder,
        private WorkCalendar $calendar,
    ) {}

    public function handle(FingerprintCorrection $correction, ?User $approver): void
    {
        if (! $approver instanceof User) {
            throw new LogicException("Correction {$correction->id} was approved without a recorded approver.");
        }

        $employee = $correction->employee;
        $date = CarbonImmutable::parse($correction->date->toDateString());
        $inAt = $correction->requested_in === null ? null : $date->setTimeFromTimeString($correction->requested_in);
        $outAt = $correction->requested_out === null ? null
            : ($correction->requested_out_next_day ? $date->addDay() : $date)->setTimeFromTimeString($correction->requested_out);

        $this->check->assertStillApplicable($employee, $date, array_values(array_filter([$inAt, $outAt])));

        [$windowStart, $windowEnd] = $this->shiftWindow($correction, $date, $inAt, $outAt);
        $reason = __('attendance_corrections.superseded', ['id' => $correction->id]);

        $dayPunches = AttendancePunch::query()
            ->where('employee_id', $employee->id)
            ->whereNull('voided_at')
            ->where('punched_at', '>=', $windowStart)
            ->where('punched_at', '<=', $windowEnd)
            ->lockForUpdate()
            ->get();

        foreach ($dayPunches as $punch) {
            $superseded = ($inAt !== null && $punch->punched_at->lessThan($inAt))
                || ($outAt !== null && $punch->punched_at->greaterThan($outAt));

            if ($superseded && $punch->voided_at === null) {
                $this->void->void($punch, $approver, $reason);
            }
        }

        foreach (array_filter([$inAt, $outAt]) as $at) {
            $this->record->create($approver, $employee, $at, $correction->reason, $correction->id);
        }

        $this->recorder->dispatchRecalculation([$employee->id => [$date->toDateString(), $date->subDay()->toDateString()]]);
    }

    /**
     * The day's own shift window: its scheduled hours ± the same tolerance as at submission. The schedule
     * resolved for the date is used even if the date is no longer a working day; with no hours at all, the
     * requested times themselves bound the window (nothing outside them is touched).
     *
     * @return array{CarbonImmutable, CarbonImmutable}
     */
    private function shiftWindow(FingerprintCorrection $correction, CarbonImmutable $date, ?CarbonImmutable $inAt, ?CarbonImmutable $outAt): array
    {
        $resolved = $this->calendar->scheduleFor($correction->employee, $date);
        $hours = $resolved instanceof ResolvedSchedule ? $this->calendar->hoursOf($resolved, $date) : null;

        if ($hours instanceof WorkingHours) {
            return [
                $hours->startsAt->subHours(CheckCorrectionRequest::TOLERANCE_HOURS),
                $hours->endsAt->addHours(CheckCorrectionRequest::TOLERANCE_HOURS),
            ];
        }

        $from = $inAt ?? $outAt;
        $to = $outAt ?? $inAt;

        if ($from === null || $to === null) {
            throw new LogicException("Correction {$correction->id} has neither a check-in nor a check-out (DB check).");
        }

        return [$from, $to];
    }
}
