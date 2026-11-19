<?php

namespace Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Custody\Enums\CountFrequency;
use Modules\Custody\Models\InventoryCountSchedule;

/**
 * Every department with shared custody, quarterly, due today.
 *
 * @extends Factory<InventoryCountSchedule>
 */
class InventoryCountScheduleFactory extends Factory
{
    protected $model = InventoryCountSchedule::class;

    public function definition(): array
    {
        return [
            'department_id' => null,
            'frequency' => CountFrequency::Quarterly,
            'next_due_on' => now()->toDateString(),
            'is_active' => true,
        ];
    }
}
