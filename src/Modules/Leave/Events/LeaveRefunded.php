<?php

declare(strict_types=1);

namespace Modules\Leave\Events;

/**
 * E4: days of a pending or approved request stopped being working days (a holiday was added, or the weekend
 * changed) and were refunded automatically (after commit).
 */
final readonly class LeaveRefunded
{
    /** @param  list<string>  $dates  Y-m-d */
    public function __construct(
        public string $leaveRequestId,
        public array $dates,
        public float $amount,
        /** holiday | weekend */
        public string $reason,
    ) {}
}
