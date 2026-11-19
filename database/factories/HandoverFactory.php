<?php

namespace Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Employees\Models\Employee;
use Modules\Store\Enums\RecipientType;
use Modules\Store\Models\Handover;

/**
 * A direct handover record to an employee (who also receives it), WITHOUT lines or stock movements.
 *
 * @extends Factory<Handover>
 */
class HandoverFactory extends Factory
{
    protected $model = Handover::class;

    public function definition(): array
    {
        return [
            'number' => 'HO-'.now()->format('Y').'-'.fake()->unique()->numerify('9####'),
            'item_request_id' => null,
            'recipient_type' => RecipientType::Employee,
            'recipient_employee_id' => Employee::factory(),
            'recipient_department_id' => null,
            'received_by_employee_id' => fn (array $attributes): mixed => $attributes['recipient_employee_id'],
            'handed_over_by_user_id' => null,
            'handed_over_at' => now(),
            'reason' => 'Factory handover',
            'notes' => null,
            'acknowledged_at' => null,
            'acknowledged_by_user_id' => null,
            'transferred_from_custody_id' => null,
        ];
    }
}
