<?php

declare(strict_types=1);

namespace Modules\Calendar\Actions;

use Carbon\CarbonImmutable;
use Modules\Calendar\Services\EmployeeDaySchedule;
use Modules\Calendar\Services\ResolvedSchedule;
use Modules\Calendar\Services\WorkCalendar;
use Modules\Employees\Models\Employee;

final readonly class GetEmployeeSchedule
{
    public function __construct(private WorkCalendar $calendar) {}

    public function handle(Employee $employee, CarbonImmutable $date): EmployeeDaySchedule
    {
        $isWeekend = $this->calendar->isWeekend($date);
        $isHoliday = $this->calendar->isHoliday($date);
        $isWorkingDay = ! $isWeekend && ! $isHoliday;
        $resolved = $this->calendar->scheduleFor($employee, $date);

        return new EmployeeDaySchedule(
            $employee,
            $date,
            $isWeekend,
            $isHoliday,
            $isWorkingDay,
            $resolved,
            $resolved?->schedule->versionOn($date),
            $isWorkingDay && $resolved instanceof ResolvedSchedule ? $this->calendar->hoursOf($resolved, $date) : null,
        );
    }
}
