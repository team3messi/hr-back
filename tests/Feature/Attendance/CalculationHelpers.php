<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Modules\Attendance\Models\AttendanceDay;
use Modules\Attendance\Models\AttendancePunch;
use Modules\Attendance\Services\Calculation\DayCalculator;
use Modules\Calendar\Models\ScheduleAssignment;
use Modules\Calendar\Models\WorkSchedule;
use Modules\Employees\Models\Employee;

require_once __DIR__.'/../Leave/Support/helpers.php';

/*
| Helpers for the attendance calculation tests (worker 2). Prefixed `atc`. The company schedule from lvSetup() is
| Saturday–Thursday 08:00–16:00, Friday is the weekend; "today" is Thursday 19 November 2026 in these tests.
*/

if (! function_exists('atcPunch')) {
    function atcPunch(Employee $employee, string $at, bool $voided = false): AttendancePunch
    {
        $factory = AttendancePunch::factory()->at($at);

        return ($voided ? $factory->voided() : $factory)->create([
            'employee_id' => $employee->id,
            'fingerprint_id' => $employee->fingerprint_id,
        ]);
    }

    function atcDay(Employee $employee, string $date): ?AttendanceDay
    {
        return app(DayCalculator::class)->calculate($employee, CarbonImmutable::parse($date));
    }

    /** Gives the employee their own schedule (e.g. a night shift) since 2000. */
    function atcSchedule(Employee $employee, string $start, string $end, bool $crossesMidnight = false, array $weekdays = [6, 0, 1, 2, 3, 4]): WorkSchedule
    {
        $schedule = WorkSchedule::factory()->withHours($start, $end, $weekdays, $crossesMidnight)->create();
        ScheduleAssignment::factory()->forEmployee($employee)->create(['work_schedule_id' => $schedule->id, 'effective_from' => '2000-01-01']);

        return $schedule;
    }
}
