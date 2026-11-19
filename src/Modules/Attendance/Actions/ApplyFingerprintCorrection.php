<?php

declare(strict_types=1);

namespace Modules\Attendance\Actions;

use Carbon\CarbonImmutable;
use LogicException;
use Modules\Attendance\Models\AttendancePunch;
use Modules\Attendance\Models\FingerprintCorrection;
use Modules\Attendance\Services\PunchRecorder;
use Modules\Identity\Models\User;

/**
 * Applies an APPROVED fingerprint correction (T7, Q2), inside the engine's final-approval transaction:
 *  1. voids the day's valid punches the correction supersedes (with a requested check-in: those before it; with
 *     a requested check-out: those after it), reason "superseded by correction", voided by the final approver;
 *  2. adds the corrected punch(es): source correction, linked to the correction, with its reason;
 *  3. asks for the day to be recalculated (dispatched after commit).
 * The originals are never deleted: voided punches stay visible, flagged.
 */
final readonly class ApplyFingerprintCorrection
{
    /** A night shift's punches up to this hour of the next morning belong to the start day (A4). */
    public const int NEXT_MORNING_HOURS = 12;

    public function __construct(
        private VoidPunch $void,
        private RecordManualPunch $record,
        private PunchRecorder $recorder,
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

        $windowEnd = $correction->requested_out_next_day ? $date->addDay()->addHours(self::NEXT_MORNING_HOURS) : $date->addDay();
        $reason = __('attendance_corrections.superseded', ['id' => $correction->id]);

        $dayPunches = AttendancePunch::query()
            ->where('employee_id', $employee->id)
            ->whereNull('voided_at')
            ->where('punched_at', '>=', $date)
            ->where('punched_at', '<', $windowEnd)
            ->get();

        foreach ($dayPunches as $punch) {
            $superseded = ($inAt !== null && $punch->punched_at->lessThan($inAt))
                || ($outAt !== null && $punch->punched_at->greaterThan($outAt));

            if ($superseded) {
                $this->void->void($punch, $approver, $reason);
            }
        }

        foreach (array_filter([$inAt, $outAt]) as $at) {
            $this->record->create($approver, $employee, $at, $correction->reason, $correction->id);
        }

        $this->recorder->dispatchRecalculation([$employee->id => [$date->toDateString(), $date->subDay()->toDateString()]]);
    }
}
