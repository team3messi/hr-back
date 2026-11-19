<?php

namespace Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Employees\Models\Employee;
use Modules\Requests\Enums\AdministrativeNeedStatus;
use Modules\Requests\Models\AdministrativeNeed;

/**
 * @extends Factory<AdministrativeNeed>
 */
class AdministrativeNeedFactory extends Factory
{
    protected $model = AdministrativeNeed::class;

    public function definition(): array
    {
        return [
            'employee_id' => Employee::factory(),
            'title' => fake()->randomElement(['طلب قرطاسية', 'تصليح باب', 'طلب جهاز']),
            'description' => fake()->sentence(),
            'status' => AdministrativeNeedStatus::Pending,
            'completion_note' => null,
            'completed_by_user_id' => null,
            'completed_at' => null,
            'submitted_by_user_id' => null,
        ];
    }

    public function status(AdministrativeNeedStatus $status): static
    {
        return $this->state(fn (): array => [
            'status' => $status,
            'completed_at' => $status === AdministrativeNeedStatus::Completed ? now() : null,
        ]);
    }
}
