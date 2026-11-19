<?php

declare(strict_types=1);

namespace Modules\Employees\Policies;

use Modules\Employees\Models\Contract;
use Modules\Employees\Models\Employee;
use Modules\Identity\Enums\Permission;
use Modules\Identity\Models\User;

/**
 * Contracts (matrix, section 4): view = own or `contracts.view_all`; create / edit / delete =
 * `contracts.manage`. Department managers have NO access to their staff's contracts.
 */
final class ContractPolicy
{
    /** Contracts of $employee. */
    public function viewAny(User $user, Employee $employee): bool
    {
        return $user->employee_id === $employee->id || $user->can(Permission::ContractsViewAll->value);
    }

    public function view(User $user, Contract $contract): bool
    {
        return $user->employee_id === $contract->employee_id || $user->can(Permission::ContractsViewAll->value);
    }

    public function create(User $user): bool
    {
        return $user->can(Permission::ContractsManage->value);
    }

    public function update(User $user): bool
    {
        return $user->can(Permission::ContractsManage->value);
    }

    public function delete(User $user): bool
    {
        return $user->can(Permission::ContractsManage->value);
    }
}
