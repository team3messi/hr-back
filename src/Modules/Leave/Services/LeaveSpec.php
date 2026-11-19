<?php

declare(strict_types=1);

namespace Modules\Leave\Services;

use Carbon\CarbonImmutable;

/** What a request (or quote) asks for. $endsOn null = single date, or computed for fixed-length types. */
final readonly class LeaveSpec
{
    public function __construct(
        public CarbonImmutable $startsOn,
        public ?CarbonImmutable $endsOn = null,
        public ?string $startsAt = null,
        public ?string $endsAt = null,
    ) {}
}
