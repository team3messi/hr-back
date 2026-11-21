<?php

declare(strict_types=1);

namespace Modules\Employees\Enums;

enum TerminationRequestStatus: string
{
    case Pending = 'pending';
    case Approved = 'approved';
    case Rejected = 'rejected';
    case Cancelled = 'cancelled';
}
