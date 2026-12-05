<?php

namespace Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Employees\Enums\EmploymentType;
use Modules\Employees\Models\Employee;
use Modules\Employees\Models\EmployeeJobHistory;
use Modules\Organization\Models\Department;
use Modules\Organization\Models\JobTitle;

/**
 * @extends Factory<EmployeeJobHistory>
 */
class EmployeeJobHistoryFactory extends Factory
{
    protected $model = EmployeeJobHistory::class;

    public function definition(): array
    {
        return [
            'employee_id' => Employee::factory(),
            'department_id' => Department::factory(),
            'job_title_id' => JobTitle::factory(),
            'employment_type' => EmploymentType::permanent(),
            'started_on' => fake()->dateTimeBetween('-5 years', '-1 year')->format('Y-m-d'),
            'ended_on' => null,
            'changed_by_user_id' => null,
        ];
    }
}
