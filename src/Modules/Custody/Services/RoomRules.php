<?php

declare(strict_types=1);

namespace Modules\Custody\Services;

use Illuminate\Validation\ValidationException;
use Modules\Organization\Models\Department;

/**
 * The shape rules of a room (R1), checked on the FINAL state of a create or an edit:
 *  - the department exists and is active;
 *  - a general room belongs to an HR department (`is_admin_hr`).
 */
final class RoomRules
{
    public function check(string $departmentId, bool $general): void
    {
        $department = Department::query()->find($departmentId);

        if (! $department instanceof Department || ! $department->is_active) {
            throw ValidationException::withMessages(['department_id' => __('custody.rooms.department_invalid')]);
        }

        if ($general && $department->getAttribute('is_admin_hr') !== true) {
            throw ValidationException::withMessages(['general' => __('custody.rooms.general_outside_hr')]);
        }
    }
}
