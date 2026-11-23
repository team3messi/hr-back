<?php

declare(strict_types=1);

namespace Modules\Custody\Services;

use Illuminate\Validation\ValidationException;
use Modules\Employees\Models\Employee;
use Modules\Organization\Models\Department;

/**
 * The shape rules of a room (R1 / R2), checked on the FINAL state of a create or an edit:
 *  - the department exists and is active;
 *  - a general room belongs to an HR department (`is_admin_hr`) and has a responsible: any active employee;
 *  - any other room's responsible (optional) is an active employee of the room's department.
 */
final class RoomRules
{
    public function check(string $departmentId, bool $general, ?string $responsibleId): void
    {
        $department = Department::query()->find($departmentId);

        if (! $department instanceof Department || ! $department->is_active) {
            throw ValidationException::withMessages(['department_id' => __('custody.rooms.department_invalid')]);
        }

        if ($general && $department->getAttribute('is_admin_hr') !== true) {
            throw ValidationException::withMessages(['general' => __('custody.rooms.general_outside_hr')]);
        }

        if ($responsibleId === null) {
            if ($general) {
                throw ValidationException::withMessages(['responsible_employee_id' => __('custody.rooms.general_needs_responsible')]);
            }

            return;
        }

        $responsible = Employee::query()->find($responsibleId);
        $valid = $responsible instanceof Employee && $responsible->isActive()
            && ($general || $responsible->department_id === $department->id);

        if (! $valid) {
            throw ValidationException::withMessages(['responsible_employee_id' => __($general ? 'custody.rooms.responsible_inactive' : 'custody.rooms.responsible_not_in_department')]);
        }
    }
}
