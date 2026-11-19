<?php

declare(strict_types=1);

namespace Modules\Attendance\Actions;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Modules\Attendance\Enums\DayStatus;
use Modules\Attendance\Events\DayIncomplete;
use Modules\Attendance\Events\EmployeeAbsent;
use Modules\Attendance\Models\AttendanceDay;

/**
 * Nightly (attendance:compute-previous-day): computes YESTERDAY for every employee employed then, and notifies
 * the unexcused absences (EmployeeAbsent, T2) and incomplete days (DayIncomplete, T4) once per employee and date:
 * absence_notified_at / incomplete_notified_at are set under a row lock, so re-runs never notify twice.
 */
final readonly class ComputePreviousDayAttendance
{
    public function __construct(private RecalculateAttendance $recalculate) {}

    /** @return array{computed: int, absent: int, incomplete: int} */
    public function handle(CarbonImmutable $today): array
    {
        $yesterday = $today->startOfDay()->subDay();
        $computed = $this->recalculate->handle(null, $yesterday, $yesterday);
        $absent = 0;
        $incomplete = 0;

        $days = AttendanceDay::query()
            ->whereDate('date', $yesterday->toDateString())
            ->where(fn ($q) => $q
                ->where(fn ($a) => $a->where('status', DayStatus::Absent)->where('is_excused', false)->whereNull('absence_notified_at'))
                ->orWhere(fn ($i) => $i->where('status', DayStatus::Incomplete)->whereNull('incomplete_notified_at')))
            ->pluck('id');

        foreach ($days as $id) {
            DB::transaction(function () use ($id, &$absent, &$incomplete): void {
                $day = AttendanceDay::query()->lockForUpdate()->find($id);

                if (! $day instanceof AttendanceDay) {
                    return;
                }

                $date = $day->date->toDateString();

                if ($day->status === DayStatus::Absent && ! $day->is_excused && $day->absence_notified_at === null) {
                    $day->forceFill(['absence_notified_at' => now()])->save();
                    EmployeeAbsent::dispatch($day->employee_id, $date);
                    $absent++;
                } elseif ($day->status === DayStatus::Incomplete && $day->incomplete_notified_at === null) {
                    $day->forceFill(['incomplete_notified_at' => now()])->save();
                    DayIncomplete::dispatch($day->employee_id, $date);
                    $incomplete++;
                }
            });
        }

        return ['computed' => $computed, 'absent' => $absent, 'incomplete' => $incomplete];
    }
}
