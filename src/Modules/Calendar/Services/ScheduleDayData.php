<?php

declare(strict_types=1);

namespace Modules\Calendar\Services;

/** Input for one weekday of a work schedule. Times are HH:MM. */
final readonly class ScheduleDayData
{
    public function __construct(
        public int $weekday,
        public string $startsAt,
        public string $endsAt,
        public bool $crossesMidnight,
    ) {}
}
