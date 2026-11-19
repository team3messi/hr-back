<?php

declare(strict_types=1);

namespace Modules\Complaints\Enums;

/** Why an accused party forces a minimum level (frozen at filing). */
enum ForcedLevelReason: string
{
    case None = 'none';
    case ComplainantsManager = 'complainants_manager';
    case ComplainantsDepartment = 'complainants_department';
    case AdministrationHrStaff = 'administration_hr_staff';
    case AdministrationHrDepartment = 'administration_hr_department';
    case DeputyCeo = 'deputy_ceo';
    case Ceo = 'ceo';
}
