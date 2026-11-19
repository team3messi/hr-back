<?php

declare(strict_types=1);

namespace Modules\Organization\Policies;

use Modules\Identity\Enums\Permission;
use Modules\Identity\Models\User;

/**
 * Departments are readable by any logged-in user (S9: dropdowns, no personal data);
 * writing needs `organization.manage`.
 */
final class DepartmentPolicy
{
    public function viewAny(User $user): bool
    {
        return true;
    }

    public function view(User $user): bool
    {
        return true;
    }

    public function create(User $user): bool
    {
        return $user->can(Permission::OrganizationManage->value);
    }

    public function update(User $user): bool
    {
        return $user->can(Permission::OrganizationManage->value);
    }
}
