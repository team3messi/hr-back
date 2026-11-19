<?php

declare(strict_types=1);

namespace Modules\Circulars\Enums;

/**
 * Who receives a circular (§8, decision #13): a manager's own department (subtree); Administration's circulars to
 * department heads (acknowledgment mandatory), to all employees, or to chosen departments (subtrees).
 */
enum CircularScope: string
{
    case Department = 'department';
    case DepartmentHeads = 'department_heads';
    case AllEmployees = 'all_employees';
    case Departments = 'departments';

    public function isOrganizational(): bool
    {
        return $this !== self::Department;
    }
}
