<?php

declare(strict_types=1);

namespace Modules\Workflow\Enums;

enum StepStatus: string
{
    case Waiting = 'waiting';
    case Pending = 'pending';
    case Approved = 'approved';
    case Rejected = 'rejected';
    case Skipped = 'skipped';
}
