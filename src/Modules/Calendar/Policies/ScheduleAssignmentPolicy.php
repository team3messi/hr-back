<?php

declare(strict_types=1);

namespace Modules\Calendar\Policies;

use Modules\Calendar\Models\ScheduleAssignment;
use Modules\Identity\Enums\Permission;
use Modules\Identity\Models\User;

final class ScheduleAssignmentPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->can(Permission::SchedulesViewAll->value);
    }

    public function create(User $user): bool
    {
        return $user->can(Permission::SchedulesManage->value);
    }

    public function update(User $user, ScheduleAssignment $model): bool
    {
        return $user->can(Permission::SchedulesManage->value);
    }

    public function delete(User $user, ScheduleAssignment $model): bool
    {
        return $user->can(Permission::SchedulesManage->value);
    }
}
