<?php

declare(strict_types=1);

namespace Modules\Leave\Events;

/** HR recorded leave for an employee: approved immediately, no approval chain (after commit). */
final readonly class LeaveRecorded
{
    public function __construct(public string $leaveRequestId) {}
}
