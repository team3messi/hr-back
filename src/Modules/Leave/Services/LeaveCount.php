<?php

declare(strict_types=1);

namespace Modules\Leave\Services;

use Carbon\CarbonImmutable;

/**
 * Result of DayCounter: the counted days and their total (days, or minutes for hourly leave).
 * For hourly leave, $startsAt/$endsAt are the leave's exact datetimes inside the shift.
 */
final readonly class LeaveCount
{
    /** @param  list<CountedDay>  $days */
    public function __construct(
        public array $days,
        public float $total,
        public ?CarbonImmutable $startsAt = null,
        public ?CarbonImmutable $endsAt = null,
    ) {}
}
