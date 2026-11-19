<?php

declare(strict_types=1);

namespace Modules\Attendance\Actions;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Modules\Attendance\Models\AttendanceDay;
use Modules\Attendance\Services\Calculation\CalculationContext;
use Modules\Attendance\Services\Calculation\DayCalculator;
use Modules\Attendance\Services\Calculation\LatenessWarnings;
use Modules\Attendance\Services\Calculation\PunchWindow;
use Modules\Calendar\Services\WorkCalendar;
use Modules\Employees\Models\Employee;

/**
 * Recalculates attendance days (T9). Per employee: ONE transaction under the advisory lock "attendance:{employee}"
 * (concurrent triggers never interleave), with the run's data loaded once AFTER the lock (CalculationContext), so
 * a run never writes data read before a newer run. Idempotent.
 *
 * Future dates are skipped. TODAY is computed only while it has valid punches in its window; without them an
 * existing row for today is deleted (e.g. today's only punch was voided). $closedOnly limits the run to dates
 * whose punch window has closed (used by the finalization job). The T3 lateness warning is then checked for every
 * month touched.
 */
final readonly class RecalculateAttendance
{
    public function __construct(
        private DayCalculator $calculator,
        private PunchWindow $window,
        private LatenessWarnings $warnings,
        private WorkCalendar $calendar,
    ) {}

    /**
     * @param  list<string>|null  $employeeIds  null = every employee employed during the range
     * @return int number of days computed
     */
    public function handle(?array $employeeIds, CarbonImmutable $from, CarbonImmutable $to, bool $closedOnly = false): int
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
            ->chunkById(50, function ($employees) use ($from, $to, $closedOnly, &$computed): void {
                foreach ($employees as $employee) {
                    $computed += count($this->forEmployee($employee, $from, $to, $closedOnly));
                }
            });

        return $computed;
    }

    /**
     * Recalculates one employee's dates; same rules for today and the future.
     *
     * @return list<AttendanceDay> the rows computed (rows deleted outside the employment are not listed)
     */
    public function forEmployee(Employee $employee, CarbonImmutable $from, CarbonImmutable $to, bool $closedOnly = false): array
    {
        $today = CarbonImmutable::today();
        $from = $from->startOfDay();
        $to = $to->startOfDay()->min($today);

        if ($to->lt($from)) {
            return [];
        }

        $rows = DB::transaction(function () use ($employee, $from, $to, $today, $closedOnly): array {
            DB::select('SELECT pg_advisory_xact_lock(hashtext(?))', ['attendance:'.$employee->id]);
            $context = new CalculationContext($this->calendar, $employee, $from, $to);
            $rows = [];

            for ($date = $from; $date->lte($to); $date = $date->addDay()) {
                if ($closedOnly && ! $this->window->isClosed($employee, $date, $context)) {
                    continue;
                }

                if ($date->equalTo($today) && ! $this->hasPunches($employee, $date, $context)) {
                    AttendanceDay::query()->where('employee_id', $employee->id)->whereDate('date', $date->toDateString())->delete();

                    continue;
                }

                $row = $this->calculator->calculate($employee, $date, $context);

                if ($row instanceof AttendanceDay) {
                    $rows[] = $row;
                }
            }

            return $rows;
        });

        $months = [];

        foreach ($rows as $row) {
            $months[$row->date->format('Y-m')] = [$row->date->year, $row->date->month];
        }

        foreach ($months as [$year, $month]) {
            $this->warnings->check($employee, $year, $month);
        }

        return $rows;
    }

    private function hasPunches(Employee $employee, CarbonImmutable $date, CalculationContext $context): bool
    {
        [$windowFrom, $windowTo] = $this->window->for($employee, $date, $context);

        return $context->punchesBetween($windowFrom, $windowTo) !== [];
    }
}
