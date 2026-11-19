<?php

namespace Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Employees\Models\Employee;
use Modules\Leave\Models\EmployeeLeaveEntitlement;
use Modules\Leave\Models\LeaveType;

/**
 * @extends Factory<EmployeeLeaveEntitlement>
 */
class EmployeeLeaveEntitlementFactory extends Factory
{
    protected $model = EmployeeLeaveEntitlement::class;

    public function definition(): array
    {
        return [
            'employee_id' => Employee::factory(),
            'leave_type_id' => LeaveType::factory()->accrual(),
            'amount' => 21,
            'effective_from' => '2020-01-01',
            'reason' => null,
            'created_by_user_id' => null,
        ];
    }
}
