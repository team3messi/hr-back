<?php

declare(strict_types=1);

namespace Modules\Attendance\Policies;

use Modules\Attendance\Actions\ApproveAttendanceDevice;
use Modules\Attendance\Models\AttendanceDevice;
use Modules\Identity\Enums\Permission;
use Modules\Identity\Enums\Role;
use Modules\Identity\Models\User;

/** Device registration (T6): attendance.devices (system_admin, hr). No personal data involved. */
final class AttendanceDevicePolicy
{
    public function viewAny(User $user): bool
    {
        return $user->can(Permission::AttendanceDevices->value) || self::approvalQueueOnly($user);
    }

    public function view(User $user, AttendanceDevice $device): bool
    {
        return $user->can(Permission::AttendanceDevices->value)
            || (self::approvalQueueOnly($user) && ! $device->isApproved() && ApproveAttendanceDevice::mayApprove($user, $device));
    }

    /**
     * Owner decision 2026-11-22: the CEO / the Deputy (without `attendance.devices`) see only the PENDING devices they
     * may approve (never ones they set up). Read-only except Approve.
     */
    public static function approvalQueueOnly(User $user): bool
    {
        return $user->is_active && ! $user->can(Permission::AttendanceDevices->value) && $user->hasRole([Role::Ceo->value, Role::DeputyCeo->value]);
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
