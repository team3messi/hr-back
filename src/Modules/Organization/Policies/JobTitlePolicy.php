<?php

declare(strict_types=1);

namespace Modules\Organization\Policies;

use Modules\Identity\Enums\Permission;
use Modules\Identity\Models\User;

/**
 * Job titles are readable by any logged-in user (S9); writing needs `organization.manage`.
 */
final class JobTitlePolicy
{
    public function viewAny(User $user): bool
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

    public function delete(User $user): bool
    {
        return $user->can(Permission::OrganizationManage->value);
    }
}
