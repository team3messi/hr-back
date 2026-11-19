<?php

declare(strict_types=1);

namespace Modules\Attendance\Actions;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Modules\Attendance\Enums\DayStatus;
use Modules\Attendance\Events\DayIncomplete;
use Modules\Attendance\Events\EmployeeAbsent;
use Modules\Attendance\Models\AttendanceDay;
use Modules\Employees\Models\Employee;

/**
 * attendance:finalize-days (hourly). For the last LOOKBACK_DAYS dates (yesterday and before), computes each
 * employee's date once its punch window has CLOSED (a night shift is still running after midnight, so it is only
 * finalized the next morning), then notifies unexcused absences (EmployeeAbsent, T2) and incomplete days
 * (DayIncomplete, T4) once per employee and date: absence_notified_at / incomplete_notified_at are set under the
 * employee's attendance lock, so re-runs never notify twice. Missed runs are caught up within the lookback.
 */
final readonly class FinalizeAttendanceDays
{
    public const int LOOKBACK_DAYS = 3;

    public function __construct(private RecalculateAttendance $recalculate) {}

    /** @return array{computed: int, absent: int, incomplete: int} */
    public function handle(CarbonImmutable $today): array
    {
        $to = $today->startOfDay()->subDay();
        $from = $to->subDays(self::LOOKBACK_DAYS - 1);
        $result = ['computed' => 0, 'absent' => 0, 'incomplete' => 0];

        Employee::query()
            ->whereDate('hire_date', '<=', $to->toDateString())
            ->where(fn ($q) => $q->whereNull('terminated_at')->orWhereDate('terminated_at', '>=', $from->toDateString()))
            ->orderBy('id')
            ->chunkById(50, function ($employees) use ($from, $to, &$result): void {
                foreach ($employees as $employee) {
                    // Only the days whose punch window has CLOSED are finalized, and only those are notified.
                    $rows = $this->recalculate->forEmployee($employee, $from, $to, closedOnly: true);
                    $result['computed'] += count($rows);

                    foreach ($rows as $row) {
                        $this->notify($row->id, $result);
                    }
                }
            });

        return $result;
    }

    /** @param  array{computed: int, absent: int, incomplete: int}  $result */
    private function notify(string $dayId, array &$result): void
    {
        DB::transaction(function () use ($dayId, &$result): void {
            $day = AttendanceDay::query()->find($dayId);

            if (! $day instanceof AttendanceDay) {
                return;
            }

            DB::select('SELECT pg_advisory_xact_lock(hashtext(?))', ['attendance:'.$day->employee_id]);
            $day->refresh();
            $date = $day->date->toDateString();

            if ($day->status === DayStatus::Absent && ! $day->is_excused && $day->absence_notified_at === null) {
                $day->forceFill(['absence_notified_at' => now()])->save();
                EmployeeAbsent::dispatch($day->employee_id, $date);
                $result['absent']++;
            } elseif ($day->status === DayStatus::Incomplete && $day->incomplete_notified_at === null) {
                $day->forceFill(['incomplete_notified_at' => now()])->save();
                DayIncomplete::dispatch($day->employee_id, $date);
                $result['incomplete']++;
            }
        });
    }
}
