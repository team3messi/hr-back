<?php

declare(strict_types=1);

namespace Modules\Calendar\Policies;

use Modules\Calendar\Models\ScheduleOverride;
use Modules\Identity\Enums\Permission;
use Modules\Identity\Enums\Role;
use Modules\Identity\Models\User;

final class ScheduleOverridePolicy
{
    public function viewAny(User $user): bool
    {
        return $user->can(Permission::SchedulesViewAll->value) || self::approvalQueueOnly($user);
    }

    /**
     * Owner decision 2026-11-22: the CEO / the Deputy (without the schedules permissions) see only the overrides
     * waiting for them: pending, or with a pending deletion, that they may approve. Read-only except Approve.
     */
    public static function approvalQueueOnly(User $user): bool
    {
        return $user->is_active && ! $user->can(Permission::SchedulesViewAll->value) && $user->hasRole([Role::Ceo->value, Role::DeputyCeo->value]);
    }

    public function create(User $user): bool
    {
        return $user->can(Permission::SchedulesManage->value);
    }

    public function update(User $user, ScheduleOverride $model): bool
    {
        return $user->can(Permission::SchedulesManage->value);
    }

    public function delete(User $user, ScheduleOverride $model): bool
    {
        return $user->can(Permission::SchedulesManage->value);
    }
}
