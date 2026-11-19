<?php

declare(strict_types=1);

namespace Modules\Circulars\Policies;

use Modules\Circulars\Enums\CircularScope;
use Modules\Circulars\Models\Circular;
use Modules\Circulars\Models\CircularRecipient;
use Modules\Identity\Enums\Permission;
use Modules\Identity\Models\User;
use Modules\Organization\Models\Department;

/**
 * Circulars (§8, decisions #13–#15): a department manager publishes to their own department (subtree);
 * circulars.publish_org (Administration) publishes to department heads, all employees or chosen departments.
 * A circular is visible to its recipients, its author and circulars.view_all; the author or circulars.publish_org
 * may withdraw it; recipient lists for the author and circulars.view_all.
 */
final class CircularPolicy
{
    public function publish(User $user, CircularScope $scope, ?Department $department): bool
    {
        if ($scope->isOrganizational()) {
            return $user->can(Permission::CircularsPublishOrg->value);
        }

        return $department instanceof Department
            && in_array($department->id, $user->employee?->managedDepartmentSubtreeIds() ?? [], true);
    }

    public function view(User $user, Circular $circular): bool
    {
        return $user->id === $circular->author_user_id
            || $user->can(Permission::CircularsViewAll->value)
            || ($user->employee_id !== null && CircularRecipient::query()->where('circular_id', $circular->id)->where('employee_id', $user->employee_id)->exists());
    }

    public function withdraw(User $user, Circular $circular): bool
    {
        return $user->id === $circular->author_user_id || $user->can(Permission::CircularsPublishOrg->value);
    }

    public function viewRecipients(User $user, Circular $circular): bool
    {
        return $user->id === $circular->author_user_id || $user->can(Permission::CircularsViewAll->value);
    }
}
