<?php

declare(strict_types=1);

namespace Modules\Attendance\Actions;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Modules\Attendance\Models\AttendancePunch;
use Modules\Attendance\Services\Calculation\DayCalculator;
use Modules\Attendance\Services\Calculation\LatenessWarnings;
use Modules\Attendance\Services\Calculation\PunchWindow;
use Modules\Employees\Models\Employee;

/**
 * Recalculates attendance days (T9): one transaction per employee and date, under an advisory lock
 * ("attendance:{employee}"), so concurrent triggers never interleave. Idempotent.
 *
 * Future dates are skipped; TODAY is computed only when the employee already has punches in today's window
 * (otherwise it would look absent mid-day). Afterwards the T3 lateness warning is checked for every month touched.
 */
final readonly class RecalculateAttendance
{
    public function __construct(
        private DayCalculator $calculator,
        private PunchWindow $window,
        private LatenessWarnings $warnings,
    ) {}

    /**
     * @param  list<string>|null  $employeeIds  null = every employee employed during the range
     * @return int number of days computed
     */
    public function handle(?array $employeeIds, CarbonImmutable $from, CarbonImmutable $to): int
    {
        $from = $from->startOfDay();
        $to = $to->startOfDay()->min(CarbonImmutable::today());

        if ($to->lt($from)) {
            return 0;
        }

        $computed = 0;

        Employee::query()
            ->when($employeeIds !== null, fn (Builder $q) => $q->whereKey($employeeIds ?? []))
            ->whereDate('hire_date', '<=', $to->toDateString())
            ->where(fn (Builder $q) => $q->whereNull('terminated_at')->orWhereDate('terminated_at', '>=', $from->toDateString()))
            ->orderBy('id')
            ->chunkById(50, function ($employees) use ($from, $to, &$computed): void {
                foreach ($employees as $employee) {
                    $computed += $this->forEmployee($employee, $from, $to);
                }
            });

        return $computed;
    }

    /** Recalculates one employee's dates (e.g. after punches); same rules for today and the future. */
    public function forEmployee(Employee $employee, CarbonImmutable $from, CarbonImmutable $to): int
    {
        $today = CarbonImmutable::today();
        $to = $to->startOfDay()->min($today);
        $computed = 0;
        $months = [];

        for ($date = $from->startOfDay(); $date->lte($to); $date = $date->addDay()) {
            if ($date->equalTo($today) && ! $this->hasPunches($employee, $date)) {
                continue;
            }

            DB::transaction(function () use ($employee, $date): void {
                DB::select('SELECT pg_advisory_xact_lock(hashtext(?))', ['attendance:'.$employee->id]);
                $this->calculator->calculate($employee, $date);
            });

            $months[$date->format('Y-m')] = [$date->year, $date->month];
            $computed++;
        }

        foreach ($months as [$year, $month]) {
            $this->warnings->check($employee, $year, $month);
        }

        return $computed;
    }

    private function hasPunches(Employee $employee, CarbonImmutable $date): bool
    {
        [$windowFrom, $windowTo] = $this->window->for($employee, $date);

        return AttendancePunch::query()->valid()
            ->where('employee_id', $employee->id)
            ->where('punched_at', '>=', $windowFrom)
            ->where('punched_at', '<', $windowTo)
            ->exists();
    }
}
