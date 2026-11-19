<?php

declare(strict_types=1);

namespace Modules\Custody\Enums;

/** Personal custody (an employee) or shared custody (a department, ST4). */
enum HolderType: string
{
    case Employee = 'employee';
    case Department = 'department';
}
