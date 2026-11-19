<?php

declare(strict_types=1);

namespace Modules\Attendance\Services\Calculation;

use Carbon\CarbonImmutable;
use Modules\Employees\Models\Employee;
use Modules\Leave\Enums\DayPart;
use Modules\Leave\Enums\LeaveRequestStatus;
use Modules\Leave\Models\LeaveRequestDay;

/**
 * The employee's APPROVED (or completed) leave on a date, from the Leave module's counted days: a full day, and/or
 * hourly leave ranges. Pending leave does not count. (Half days no longer exist: owner decision.)
 */
final readonly class LeaveOnDay
{
    /** @param  list<array{0: string, 1: string}>  $hourly  [HH:MM, HH:MM] ranges of approved hourly leave */
    public function __construct(
        public bool $fullDay,
        public array $hourly,
    ) {}

    /**
     * Every date of the range that has approved leave, in one query.
     *
     * @return array<string, self> keyed by Y-m-d
     */
    public static function forRange(Employee $employee, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $days = LeaveRequestDay::query()
            ->with('request')
            ->where('employee_id', $employee->id)
            ->whereDate('date', '>=', $from->toDateString())
            ->whereDate('date', '<=', $to->toDateString())
            ->where('is_active', true)
            ->whereHas('request', fn ($q) => $q->whereIn('status', [LeaveRequestStatus::Approved, LeaveRequestStatus::Completed]))
            ->get();

        /** @var array<string, array{full: bool, hourly: list<array{0: string, 1: string}>}> $byDate */
        $byDate = [];

        foreach ($days as $day) {
            $key = $day->date->toDateString();
            $byDate[$key] ??= ['full' => false, 'hourly' => []];

            if ($day->part === DayPart::Hours) {
                $byDate[$key]['hourly'][] = [substr($day->request->starts_at ?? '', 0, 5), substr($day->request->ends_at ?? '', 0, 5)];
            } else {
                $byDate[$key]['full'] = true;
            }
        }

        return array_map(fn (array $d): self => new self($d['full'], $d['hourly']), $byDate);
    }
}
