<?php

declare(strict_types=1);

namespace Modules\Calendar\Services;

use Carbon\CarbonImmutable;

/**
 * Concrete working hours of one employee on one day. A night shift (crossesMidnight)
 * ends on the next calendar day but belongs to the day it starts.
 */
final readonly class WorkingHours
{
    public function __construct(
        public CarbonImmutable $startsAt,
        public CarbonImmutable $endsAt,
        public bool $crossesMidnight,
    ) {}

    public function durationInMinutes(): int
    {
        return (int) $this->startsAt->diffInMinutes($this->endsAt);
    }
}
