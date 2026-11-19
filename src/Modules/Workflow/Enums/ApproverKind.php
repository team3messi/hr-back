<?php

declare(strict_types=1);

namespace Modules\Workflow\Enums;

enum ApproverKind: string
{
    /** The manager of the requester's department (walking up the tree when needed). */
    case DepartmentManager = 'department_manager';

    /** Any active user holding approver_role (e.g. hr, administration). */
    case Role = 'role';
}
