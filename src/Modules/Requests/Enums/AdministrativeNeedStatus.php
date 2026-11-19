<?php

declare(strict_types=1);

namespace Modules\Requests\Enums;

enum AdministrativeNeedStatus: string
{
    case Pending = 'pending';
    case Rejected = 'rejected';
    case Cancelled = 'cancelled';
    case Completed = 'completed';
}
