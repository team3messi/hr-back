<?php

namespace Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Custody\Models\DepartmentCustodyFollower;
use Modules\Employees\Models\Employee;
use Modules\Organization\Models\Department;

/**
 * @extends Factory<DepartmentCustodyFollower>
 */
class DepartmentCustodyFollowerFactory extends Factory
{
    protected $model = DepartmentCustodyFollower::class;

    public function definition(): array
    {
        return [
            'department_id' => Department::factory(),
            'employee_id' => fn (array $a) => Employee::factory()->inDepartment(Department::query()->whereKey($a['department_id'])->firstOrFail()),
            'appointed_by_user_id' => null,
            'appointed_at' => now(),
        ];
    }
}
