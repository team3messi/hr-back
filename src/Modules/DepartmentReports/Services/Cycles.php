<?php

declare(strict_types=1);

namespace Modules\DepartmentReports\Services;

use Modules\Performance\Models\PerformanceCycle;

/** Finds or creates the performance cycle of a month, with its deadline and escalation day (M1, M9). */
final readonly class Cycles
{
    public function __construct(private CycleCalendar $calendar) {}

    public function forMonth(int $year, int $month): PerformanceCycle
    {
        $cycle = PerformanceCycle::query()->firstOrCreate(['year' => $year, 'month' => $month], [
            'deadline_on' => $this->calendar->deadline($year, $month)->toDateString(),
            'escalation_on' => $this->calendar->escalationDay($year, $month)->toDateString(),
        ]);

        return PerformanceCycle::query()->lockForUpdate()->findOrFail($cycle->id);
    }
}
