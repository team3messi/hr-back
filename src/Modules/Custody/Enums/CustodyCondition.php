<?php

declare(strict_types=1);

namespace Modules\Custody\Enums;

/** R5: the condition of room (department) custody: جديد / مستعمل / تالف. Personal custody has none. */
enum CustodyCondition: string
{
    case New = 'new';
    case Used = 'used';
    case Damaged = 'damaged';
}
