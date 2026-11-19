<?php

declare(strict_types=1);

namespace Modules\Workflow\Enums;

enum InstanceStatus: string
{
    case Pending = 'pending';
    case Approved = 'approved';
    case Rejected = 'rejected';
    case Cancelled = 'cancelled';
    case Completed = 'completed';
}
