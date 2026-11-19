<?php

declare(strict_types=1);

namespace Modules\DepartmentReports\Actions;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Modules\DepartmentReports\Events\MonthEndAlertDue;
use Modules\DepartmentReports\Services\CycleCalendar;
use Modules\DepartmentReports\Services\Cycles;
use Modules\DepartmentReports\Services\Evaluatees;
use Modules\Organization\Models\Department;

/**
 * performance:month-end-alert (every 15 minutes): on the LAST WORKING DAY of the month, from the alert time (10:00),
 * ONE combined alert per department manager (evaluations + report, M1). Sent once: the month's cycle row is created
 * early and stamped (month_end_alerted_at). A missed day is caught up once, up to the next working day.
 */
final readonly class SendMonthEndAlert
{
    public function __construct(
        private CycleCalendar $calendar,
        private Cycles $cycles,
        private Evaluatees $evaluatees,
    ) {}

    /** @return int managers alerted (0 when not due or already sent) */
    public function handle(CarbonImmutable $now): int
    {
        $month = $this->dueMonth($now);

        if ($month === null) {
            return 0;
        }

        return DB::transaction(function () use ($month): int {
            $cycle = $this->cycles->forMonth($month->year, $month->month);

            if ($cycle->month_end_alerted_at !== null) {
                return 0;
            }

            /** @var array<string, array{departments: list<string>, count: int}> $byManager */
            $byManager = [];

            foreach (Department::query()->where('is_active', true)->whereNotNull('manager_employee_id')->orderBy('code')->get() as $department) {
                $managerId = $department->manager_employee_id;

                if ($managerId === null || ! $this->evaluatees->isActive($managerId)) {
                    continue;
                }

                $byManager[$managerId] ??= ['departments' => [], 'count' => 0];
                $byManager[$managerId]['departments'][] = $department->id;
                $byManager[$managerId]['count'] += $this->evaluatees->countFor($department, $managerId);
            }

            foreach ($byManager as $managerId => $data) {
                MonthEndAlertDue::dispatch($cycle->id, $managerId, $data['departments'], $data['count']);
            }

            $cycle->forceFill(['month_end_alerted_at' => now()])->save();

            return count($byManager);
        });
    }

    /**
     * The month whose alert is due: this month on its last working day from the alert time, or (catch-up, once) the
     * month whose last working day was the previous working day (the scheduler was down then).
     */
    private function dueMonth(CarbonImmutable $now): ?CarbonImmutable
    {
        $today = $now->startOfDay();

        foreach ([$today->startOfMonth(), $today->startOfMonth()->subMonth()] as $month) {
            $last = $this->calendar->lastWorkingDay($month->year, $month->month);

            if ($today->equalTo($last) && $now->format('H:i') >= $this->calendar->alertTime()) {
                return $month;
            }

            if ($today->gt($last) && $today->lte($this->calendar->deadlineAfter($last, 1))) {
                return $month;
            }
        }

        return null;
    }
}
