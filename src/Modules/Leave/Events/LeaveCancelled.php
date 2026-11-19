<?php

declare(strict_types=1);

namespace Modules\Leave\Events;

/** APPROVED leave cancelled before it started (R16), by the employee or HR; HR is notified (after commit). */
final readonly class LeaveCancelled
{
    public function __construct(
        public string $leaveRequestId,
        public ?string $cancelledByUserId,
    ) {}
}
