<?php

declare(strict_types=1);

namespace Modules\Leave\Events;

/**
 * V53: a reminder to choose carry-over or payout for $year's remaining annual leave (leave:year-end-reminder).
 * `final` is the last reminder, sent only to those who have not chosen.
 */
final readonly class YearEndChoiceDue
{
    /** @param  list<string>  $employeeIds */
    public function __construct(
        public array $employeeIds,
        public int $year,
        public bool $final,
    ) {}
}
