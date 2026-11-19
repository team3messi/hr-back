<?php

declare(strict_types=1);

namespace Modules\Calendar\Policies;

use Modules\Calendar\Models\WorkSchedule;
use Modules\Identity\Enums\Permission;
use Modules\Identity\Models\User;

final class WorkSchedulePolicy
{
    public function viewAny(User $user): bool
    {
        return $user->can(Permission::SchedulesViewAll->value);
    }

    public function view(User $user, WorkSchedule $schedule): bool
    {
        return $user->can(Permission::SchedulesViewAll->value);
    }

    public function create(User $user): bool
    {
        return $user->can(Permission::SchedulesManage->value);
    }

    public function update(User $user, WorkSchedule $schedule): bool
    {
        return $user->can(Permission::SchedulesManage->value);
    }

    public function delete(User $user, WorkSchedule $schedule): bool
    {
        return $user->can(Permission::SchedulesManage->value);
    }
}
