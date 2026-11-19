<?php

declare(strict_types=1);

namespace Modules\Calendar\Services;

use Carbon\CarbonImmutable;
use Modules\Calendar\Models\WorkScheduleVersion;
use Modules\Employees\Models\Employee;

/** An employee's resolved schedule and hours on one date. */
final readonly class EmployeeDaySchedule
{
    public function __construct(
        public Employee $employee,
        public CarbonImmutable $date,
        public bool $isWeekend,
        public bool $isHoliday,
        public bool $isWorkingDay,
        public ?ResolvedSchedule $resolved,
        public ?WorkScheduleVersion $version,
        public ?WorkingHours $hours,
    ) {}
}
