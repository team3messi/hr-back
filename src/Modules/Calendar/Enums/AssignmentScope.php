<?php

declare(strict_types=1);

namespace Modules\Calendar\Enums;

/**
 * Which level a schedule assignment applies to. Precedence when resolving an employee's
 * schedule: Employee > Department > Company (most specific wins).
 */
enum AssignmentScope: string
{
    case Company = 'company';
    case Department = 'department';
    case Employee = 'employee';
}
