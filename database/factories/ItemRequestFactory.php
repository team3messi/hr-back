<?php

namespace Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Employees\Models\Employee;
use Modules\Store\Enums\ItemRequestStatus;
use Modules\Store\Models\ItemRequest;

/**
 * A pending personal request WITHOUT an approval instance or lines (add ItemRequestLine::factory() rows).
 *
 * @extends Factory<ItemRequest>
 */
class ItemRequestFactory extends Factory
{
    protected $model = ItemRequest::class;

    public function definition(): array
    {
        return [
            // G-36: IR-YYYY-NNNN; factory numbers use the 9### range so they never collide with DocumentNumber's 0001…
            'number' => 'IR-'.now()->format('Y').'-'.fake()->unique()->numerify('9###'),
            'employee_id' => Employee::factory(),
            'for_department_id' => null,
            'reason' => null,
            'status' => ItemRequestStatus::Pending,
            'submitted_by_user_id' => null,
            'close_note' => null,
        ];
    }

    public function approved(): static
    {
        return $this->state(['status' => ItemRequestStatus::Approved]);
    }
}
