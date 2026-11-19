<?php

declare(strict_types=1);

namespace Modules\Complaints\Enums;

enum ComplaintStatus: string
{
    /** Waiting for a handler to take it. */
    case Open = 'open';

    /** A handler has taken it. */
    case InProgress = 'in_progress';

    /** Closed with a closing note; never reopened (CP3). */
    case Closed = 'closed';
}
