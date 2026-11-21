<?php

declare(strict_types=1);

namespace Modules\Complaints\Enums;

/**
 * Who handles the complaint now (Phase 9 / V1–V2). A normal complaint moves from the department manager to HR
 * (Administration & HR, one role); very confidential goes to the CEO; a complaint against the CEO to the Deputy CEO.
 */
enum ComplaintChannel: string
{
    case DepartmentManager = 'department_manager';
    case Hr = 'hr';
    case Ceo = 'ceo';
    case DeputyCeo = 'deputy_ceo';
}
