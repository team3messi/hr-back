<?php

declare(strict_types=1);

namespace Modules\Attendance\Policies;

use Modules\Identity\Enums\Permission;
use Modules\Identity\Models\User;

/** Device registration (T6): attendance.devices (system_admin, hr). No personal data involved. */
final class AttendanceDevicePolicy
{
    public function viewAny(User $user): bool
    {
        return $user->can(Permission::AttendanceDevices->value);
    }

    public function view(User $user): bool
    {
        return $user->can(Permission::AttendanceDevices->value);
    }

    public function create(User $user): bool
    {
        return $user->can(Permission::AttendanceDevices->value);
    }

    public function update(User $user): bool
    {
        return $user->can(Permission::AttendanceDevices->value);
    }
}
