<?php

declare(strict_types=1);

namespace Modules\Requests\Enums;

enum FaultStatus: string
{
    case Open = 'open';
    case InProgress = 'in_progress';
    case Resolved = 'resolved';
    case ClosedNotFault = 'closed_not_fault';
}
