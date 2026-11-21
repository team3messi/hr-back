<?php

declare(strict_types=1);

namespace Modules\Employees\Policies;

use Modules\Employees\Models\EmployeeTerminationRequest;
use Modules\Identity\Enums\Permission;
use Modules\Identity\Enums\Role;
use Modules\Identity\Models\User;

/** V19: who sees termination requests: HR (employees.manage) and the CEO / Deputy CEO; never one about themselves. */
final class TerminationRequestAccess
{
    public static function mayList(User $user): bool
    {
        return $user->is_active && ($user->can(Permission::EmployeesManage->value) || $user->hasRole([Role::Ceo->value, Role::DeputyCeo->value]));
    }

    public static function maySee(User $user, EmployeeTerminationRequest $request): bool
    {
        return self::mayList($user) && ($user->employee_id === null || $user->employee_id !== $request->employee_id);
    }
}
