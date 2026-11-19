<?php

declare(strict_types=1);

namespace Modules\Leave\Events;

/** HR shortened approved leave (E11), or it was shortened at termination (E6); its later days were refunded (after commit). */
final readonly class LeaveShortened
{
    public function __construct(
        public string $leaveRequestId,
        /** Y-m-d end date before the change */
        public string $oldEndsOn,
    ) {}
}
