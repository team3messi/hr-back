<?php

declare(strict_types=1);

namespace Modules\Complaints\Enums;

/** Who handles the complaint now. A normal complaint moves from the department manager to Administration. */
enum ComplaintChannel: string
{
    case DepartmentManager = 'department_manager';
    case Administration = 'administration';
    case Ceo = 'ceo';
    case Owner = 'owner';
}
