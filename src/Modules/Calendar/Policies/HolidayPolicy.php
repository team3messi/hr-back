<?php

declare(strict_types=1);

namespace Modules\Calendar\Policies;

use Modules\Calendar\Models\Holiday;
use Modules\Identity\Enums\Permission;
use Modules\Identity\Models\User;

/** Holidays are readable by every logged-in user; only schedules.manage (hr) changes them. */
final class HolidayPolicy
{
    public function viewAny(User $user): bool
    {
        return true;
    }

    public function create(User $user): bool
    {
        return $user->can(Permission::SchedulesManage->value);
    }

    public function update(User $user, Holiday $holiday): bool
    {
        return $user->can(Permission::SchedulesManage->value);
    }

    public function delete(User $user, Holiday $holiday): bool
    {
        return $user->can(Permission::SchedulesManage->value);
    }
}
