<?php

declare(strict_types=1);

namespace Modules\Calendar\Enums;

/**
 * Which rule an employee's resolved schedule came from, in precedence order:
 * Override > Employee > Department (own or nearest ancestor) > Company.
 */
enum ScheduleSource: string
{
    case Override = 'override';
    case Employee = 'employee';
    case Department = 'department';
    case Company = 'company';
}
