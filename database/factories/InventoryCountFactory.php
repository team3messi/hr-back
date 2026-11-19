<?php

namespace Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Custody\Enums\CountStatus;
use Modules\Custody\Models\InventoryCount;
use Modules\Organization\Models\Department;

/**
 * @extends Factory<InventoryCount>
 */
class InventoryCountFactory extends Factory
{
    protected $model = InventoryCount::class;

    public function definition(): array
    {
        return [
            'schedule_id' => null,
            'department_id' => Department::factory(),
            'due_on' => now()->toDateString(),
            'status' => CountStatus::Open,
            'counted_by_employee_id' => null,
            'submitted_at' => null,
            'reviewed_by_user_id' => null,
            'reviewed_at' => null,
            'notes' => null,
        ];
    }
}
