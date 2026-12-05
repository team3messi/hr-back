<?php

namespace Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Employees\Enums\EmployeeStatus;
use Modules\Employees\Enums\EmploymentType;
use Modules\Employees\Enums\Gender;
use Modules\Employees\Models\Employee;
use Modules\Organization\Models\Department;
use Modules\Organization\Models\JobTitle;

/**
 * @extends Factory<Employee>
 */
class EmployeeFactory extends Factory
{
    protected $model = Employee::class;

    public function definition(): array
    {
        return [
            'employee_number' => fake()->unique()->numerify('E#####'),
            'fingerprint_id' => fake()->unique()->numerify('#####'),
            'full_name_ar' => fake('ar_SA')->name(),
            'full_name_en' => fake()->name(),
            'gender' => fake()->randomElement(Gender::cases()),
            'date_of_birth' => fake()->dateTimeBetween('-60 years', '-20 years')->format('Y-m-d'),
            'national_id_number' => fake()->unique()->numerify('############'),
            'phone' => fake()->numerify('07#########'),
            'email' => fake()->unique()->safeEmail(),
            'address' => fake()->address(),
            'photo_path' => null,
            'department_id' => Department::factory(),
            'job_title_id' => JobTitle::factory(),
            'hire_date' => fake()->dateTimeBetween('-10 years', '-1 month')->format('Y-m-d'),
            'employment_type' => EmploymentType::permanent(),
            'status' => EmployeeStatus::Active,
            'terminated_at' => null,
            'termination_reason' => null,
        ];
    }

    public function inDepartment(Department $department): static
    {
        return $this->state(['department_id' => $department->id]);
    }

    public function terminated(): static
    {
        return $this->state([
            'status' => EmployeeStatus::Terminated,
            'terminated_at' => now()->subDay()->toDateString(),
            'termination_reason' => 'Resigned',
        ]);
    }

    /** Only the required fields filled (agreed: personal details optional). */
    public function minimal(): static
    {
        return $this->state([
            'fingerprint_id' => null,
            'full_name_en' => null,
            'date_of_birth' => null,
            'national_id_number' => null,
            'phone' => null,
            'email' => null,
            'address' => null,
        ]);
    }
}
