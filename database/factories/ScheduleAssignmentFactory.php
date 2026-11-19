<?php

namespace Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Calendar\Enums\AssignmentScope;
use Modules\Calendar\Models\ScheduleAssignment;
use Modules\Calendar\Models\WorkSchedule;
use Modules\Employees\Models\Employee;
use Modules\Organization\Models\Department;

/**
 * @extends Factory<ScheduleAssignment>
 */
class ScheduleAssignmentFactory extends Factory
{
    protected $model = ScheduleAssignment::class;

    public function definition(): array
    {
        return [
            'work_schedule_id' => WorkSchedule::factory(),
            'scope' => AssignmentScope::Company,
            'department_id' => null,
            'employee_id' => null,
            'effective_from' => '2020-01-01',
            'effective_to' => null,
        ];
    }

    public function forDepartment(Department $department): static
    {
        return $this->state(['scope' => AssignmentScope::Department, 'department_id' => $department->id]);
    }

    public function forEmployee(Employee $employee): static
    {
        return $this->state(['scope' => AssignmentScope::Employee, 'employee_id' => $employee->id]);
    }
}
