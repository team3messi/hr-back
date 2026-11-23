<?php

declare(strict_types=1);

namespace Modules\Correspondence\Enums;

/** CO3: registered → assigned → in_progress → closed; HR reopens (closed → in_progress). */
enum CorrespondenceStatus: string
{
    case Registered = 'registered';
    case Assigned = 'assigned';
    case InProgress = 'in_progress';
    case Closed = 'closed';
}
