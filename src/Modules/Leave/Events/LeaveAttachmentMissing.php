<?php

declare(strict_types=1);

namespace Modules\Leave\Events;

/**
 * E5: the final (HR) step of a leave request was activated while its required attachment (e.g. medical report)
 * is still missing; final approval is blocked until it is uploaded (after commit).
 */
final readonly class LeaveAttachmentMissing
{
    public function __construct(public string $leaveRequestId) {}
}
