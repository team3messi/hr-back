<?php

declare(strict_types=1);

namespace Modules\Calendar\Services;

use Modules\Calendar\Enums\ScheduleSource;
use Modules\Calendar\Models\ScheduleAssignment;
use Modules\Calendar\Models\ScheduleOverride;
use Modules\Calendar\Models\WorkSchedule;

/**
 * The schedule that applies to an employee on a date, and the rule it came from.
 * Exactly one of $override / $assignment is set.
 */
final readonly class ResolvedSchedule
{
    public function __construct(
        public WorkSchedule $schedule,
        public ScheduleSource $source,
        public ?ScheduleOverride $override = null,
        public ?ScheduleAssignment $assignment = null,
    ) {}
}
