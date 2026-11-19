<?php

declare(strict_types=1);

namespace Modules\Leave\Enums;

/** Mirrors the approval instance status (D11). */
enum LeaveRequestStatus: string
{
    case Pending = 'pending';
    case Approved = 'approved';
    case Rejected = 'rejected';
    case Cancelled = 'cancelled';
    case Completed = 'completed';
}
