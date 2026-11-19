<?php

declare(strict_types=1);

namespace Modules\Letters\Enums;

enum WarningSource: string
{
    case Manager = 'manager'; // a documented recommendation by the employee's manager
    case Hr = 'hr';           // started by HR directly
}
