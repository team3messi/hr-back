<?php

declare(strict_types=1);

namespace Modules\Attendance\Http\Requests\Concerns;

use Modules\Attendance\Models\AttendancePunch;
use Modules\Identity\Enums\Permission;
use Modules\Identity\Models\User;
use Modules\Shared\Services\OwnRecordGuard;
use RuntimeException;

/**
 * Who may release or void a quarantined punch: `attendance.manage`, never one's own punch (H-16, OwnRecordGuard) and
 * never a punch of a device one set up (G-46).
 */
trait AuthorizesQuarantineReview
{
    public function authorize(): bool
    {
        $user = $this->user();
        $punch = $this->route('punch');

        if (! $user instanceof User || ! $punch instanceof AttendancePunch) {
            return false;
        }

        if ($punch->device !== null && $punch->device->isSetUpBy($user)) {
            return false; // G-46
        }

        return $punch->employee_id === null
            ? $user->can(Permission::AttendanceManage->value)
            : OwnRecordGuard::mayActOn($user, $punch->employee_id, Permission::AttendanceManage);
    }

    public function viewer(): User
    {
        $user = $this->user();

        return $user instanceof User ? $user : throw new RuntimeException('Authorized without a user.');
    }
}
