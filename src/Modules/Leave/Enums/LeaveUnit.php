<?php

declare(strict_types=1);

namespace Modules\Leave\Enums;

enum LeaveUnit: string
{
    case Days = 'days';
    case Minutes = 'minutes';
}
