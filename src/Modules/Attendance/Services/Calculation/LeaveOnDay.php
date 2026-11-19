<?php

declare(strict_types=1);

namespace Modules\Attendance\Services\Calculation;

use Carbon\CarbonImmutable;
use Modules\Employees\Models\Employee;
use Modules\Leave\Enums\DayPart;
use Modules\Leave\Enums\LeaveRequestStatus;
use Modules\Leave\Models\LeaveRequestDay;

/**
 * The employee's APPROVED (or completed) leave on a date, from the Leave module's counted days. Pending leave
 * does not count.
 */
final readonly class LeaveOnDay
{
    /** @param  list<array{0: string, 1: string}>  $hourly  [HH:MM, HH:MM] ranges of approved hourly leave */
    public function __construct(
        public bool $fullDay,
        public ?DayPart $half,
        public array $hourly,
    ) {}

    public static function for(Employee $employee, CarbonImmutable $date): self
    {
        $days = LeaveRequestDay::query()
            ->with('request')
            ->where('employee_id', $employee->id)
            ->whereDate('date', $date->toDateString())
            ->where('is_active', true)
            ->whereHas('request', fn ($q) => $q->whereIn('status', [LeaveRequestStatus::Approved, LeaveRequestStatus::Completed]))
            ->get();

        $fullDay = false;
        $half = null;
        $hourly = [];

        foreach ($days as $day) {
            match ($day->part) {
                DayPart::Full => $fullDay = true,
                DayPart::FirstHalf, DayPart::SecondHalf => $half = $half === null ? $day->part : DayPart::Full,
                DayPart::Hours => $hourly[] = [substr($day->request->starts_at ?? '', 0, 5), substr($day->request->ends_at ?? '', 0, 5)],
            };
        }

        // Both halves of the same date = a full day.
        if ($half === DayPart::Full) {
            return new self(true, null, $hourly);
        }

        return new self($fullDay, $half, $hourly);
    }
}
