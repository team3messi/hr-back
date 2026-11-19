<?php

declare(strict_types=1);

namespace Modules\Leave\Actions;

use Illuminate\Validation\ValidationException;
use Modules\Employees\Models\Employee;
use Modules\Leave\Models\EmployeeLeaveEntitlement;
use Modules\Leave\Models\LeaveType;

/**
 * Per-employee entitlement override (R4): final amount, never pro-rated. Not for types without a balance.
 * Minute amounts must be whole multiples of the type's step.
 */
final class CreateEntitlementOverride
{
    public function handle(Employee $employee, LeaveType $type, float $amount, string $effectiveFrom, ?string $reason, ?string $actorUserId): EmployeeLeaveEntitlement
    {
        if (! $type->hasBalance()) {
            throw ValidationException::withMessages(['leave_type_id' => __('leave.no_balance_type')]);
        }

        if ($type->isHourly() && fmod($amount, max(1, $type->step_minutes ?? 1)) !== 0.0) {
            throw ValidationException::withMessages(['amount' => __('leave.minutes_step', ['step' => $type->step_minutes])]);
        }

        return EmployeeLeaveEntitlement::query()->create([
            'employee_id' => $employee->id,
            'leave_type_id' => $type->id,
            'amount' => $amount,
            'effective_from' => $effectiveFrom,
            'reason' => $reason,
            'created_by_user_id' => $actorUserId,
        ])->load('leaveType');
    }
}
