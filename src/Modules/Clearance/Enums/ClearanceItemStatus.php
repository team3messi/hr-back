<?php

declare(strict_types=1);

namespace Modules\Clearance\Enums;

enum ClearanceItemStatus: string
{
    case Pending = 'pending';
    case Done = 'done';
    case WrittenOff = 'written_off';
    case NotApplicable = 'not_applicable';
}
