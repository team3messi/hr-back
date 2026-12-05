<?php

namespace Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Employees\Enums\EmploymentType;
use Modules\Leave\Models\LeaveEntitlementDefault;
use Modules\Leave\Models\LeaveType;

/**
 * @extends Factory<LeaveEntitlementDefault>
 */
class LeaveEntitlementDefaultFactory extends Factory
{
    protected $model = LeaveEntitlementDefault::class;

    public function definition(): array
    {
        return [
            'leave_type_id' => LeaveType::factory(),
            'employment_type' => EmploymentType::permanent(),
            'is_eligible' => true,
            'amount' => null,
        ];
    }

    public function notEligible(): static
    {
        return $this->state(['is_eligible' => false, 'amount' => null]);
    }
}
