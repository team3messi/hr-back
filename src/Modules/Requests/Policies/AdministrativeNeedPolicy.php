<?php

declare(strict_types=1);

namespace Modules\Requests\Policies;

use Modules\Employees\Models\Employee;
use Modules\Identity\Enums\Permission;
use Modules\Identity\Models\User;
use Modules\Requests\Enums\AdministrativeNeedStatus;
use Modules\Requests\Models\AdministrativeNeed;

/**
 * Administrative needs (D10): an employee submits their own, or a manager submits on behalf of an employee
 * in their subtree (D4). Visibility: see AdministrativeNeed::isVisibleTo(). Withdraw: requester or submitter,
 * while pending. Decisions go through the approval steps (Workflow).
 */
final class AdministrativeNeedPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->employee_id !== null || $user->can(Permission::RequestsViewAll->value);
    }

    public function view(User $user, AdministrativeNeed $need): bool
    {
        return $need->isVisibleTo($user);
    }

    public function createFor(User $user, Employee $employee): bool
    {
        if ($user->employee_id === null) {
            return false;
        }

        return $user->employee_id === $employee->id || ($user->employee?->isManagerOf($employee) ?? false);
    }

    public function withdraw(User $user, AdministrativeNeed $need): bool
    {
        return $need->status === AdministrativeNeedStatus::Pending
            && ($user->employee_id === $need->employee_id || $user->id === $need->submitted_by_user_id);
    }
}
