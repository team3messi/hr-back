<?php

declare(strict_types=1);

namespace Modules\Employees\Enums;

enum EmployeeStatus: string
{
    case Active = 'active';
    case Terminated = 'terminated';
}
