<?php

declare(strict_types=1);

namespace Modules\Clearance\Enums;

enum ClearanceStatus: string
{
    case Open = 'open';
    case Complete = 'complete';
    /** A new pending item appeared after a certificate was issued (Q-CL3). */
    case Reopened = 'reopened';
}
