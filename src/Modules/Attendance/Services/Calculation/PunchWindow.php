<?php

declare(strict_types=1);

namespace Modules\Attendance\Services\Calculation;

use Carbon\CarbonImmutable;
use Modules\Calendar\Services\WorkCalendar;
use Modules\Calendar\Services\WorkingHours;
use Modules\Employees\Models\Employee;

/**
 * Which punches belong to which attendance date (A4: night-shift punches up to the next morning belong to the
 * start day). Every instant belongs to exactly one date: the boundary between date D and D+1 is midnight,
 * except after a night shift (D's working hours cross midnight), where it is the shift end + 6 hours, but never
 * later than 1 hour before D+1's shift starts (and never before the night shift ends).
 */
final readonly class PunchWindow
{
    public const int NIGHT_SHIFT_TAIL_HOURS = 6;

    public const int NEXT_SHIFT_MARGIN_HOURS = 1;

    public function __construct(private WorkCalendar $calendar) {}

    /** @return array{0: CarbonImmutable, 1: CarbonImmutable} [from, to) of the punches that belong to $date */
    public function for(Employee $employee, CarbonImmutable $date): array
    {
        $day = $date->startOfDay();

        return [$this->boundaryAfter($employee, $day->subDay()), $this->boundaryAfter($employee, $day)];
    }

    /** The first instant that no longer belongs to $date. */
    public function boundaryAfter(Employee $employee, CarbonImmutable $date): CarbonImmutable
    {
        $day = $date->startOfDay();
        $midnight = $day->addDay();
        $hours = $this->calendar->hoursFor($employee, $day);

        if (! $hours instanceof WorkingHours || ! $hours->crossesMidnight) {
            return $midnight;
        }

        $boundary = $hours->endsAt->addHours(self::NIGHT_SHIFT_TAIL_HOURS);
        $next = $this->calendar->hoursFor($employee, $midnight);

        if ($next instanceof WorkingHours) {
            $limit = $next->startsAt->subHours(self::NEXT_SHIFT_MARGIN_HOURS);
            $boundary = $boundary->min($limit)->max($hours->endsAt);
        }

        return $boundary;
    }
}
