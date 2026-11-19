<?php

declare(strict_types=1);

namespace Modules\Leave\Services;

use Carbon\CarbonImmutable;
use Modules\Leave\Enums\DayPart;

/** One counted day of a leave: days (1 or 0.5) or, for hourly leave, minutes. */
final readonly class CountedDay
{
    public function __construct(
        public CarbonImmutable $date,
        public DayPart $part,
        public float $amount,
    ) {}
}
