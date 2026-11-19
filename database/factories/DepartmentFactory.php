<?php

namespace Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Organization\Models\Department;

/**
 * @extends Factory<Department>
 */
class DepartmentFactory extends Factory
{
    protected $model = Department::class;

    public function definition(): array
    {
        return [
            'parent_id' => null,
            'manager_employee_id' => null,
            'code' => strtoupper(fake()->unique()->bothify('DEP-###??')),
            'name_ar' => 'قسم '.fake()->unique()->numerify('####'),
            'name_en' => fake()->unique()->lexify('Dept ?????'),
            'is_active' => true,
        ];
    }

    public function childOf(Department $parent): static
    {
        return $this->state(['parent_id' => $parent->id]);
    }

    public function inactive(): static
    {
        return $this->state(['is_active' => false]);
    }
}
