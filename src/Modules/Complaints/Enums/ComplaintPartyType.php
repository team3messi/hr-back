<?php

declare(strict_types=1);

namespace Modules\Complaints\Enums;

/** What an accused party is: one employee, or a department as an entity (with its whole subtree). */
enum ComplaintPartyType: string
{
    case Employee = 'employee';
    case Department = 'department';
}
