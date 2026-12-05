<?php

namespace Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Employees\Enums\EmploymentType;
use Modules\Employees\Models\Contract;
use Modules\Employees\Models\Employee;

/**
 * @extends Factory<Contract>
 */
class ContractFactory extends Factory
{
    protected $model = Contract::class;

    public function definition(): array
    {
        $start = fake()->dateTimeBetween('-2 years', '-1 month');

        return [
            'employee_id' => Employee::factory(),
            'type' => EmploymentType::fixedTerm(),
            'starts_on' => $start->format('Y-m-d'),
            'ends_on' => (clone $start)->modify('+1 year -1 day')->format('Y-m-d'),
            'file_path' => null,
            'file_original_name' => null,
            'notes' => null,
            'created_by_user_id' => null,
        ];
    }

    public function permanent(): static
    {
        return $this->state(['type' => EmploymentType::permanent(), 'ends_on' => null]);
    }
}
