<?php

namespace Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Custody\Enums\ReturnCondition;
use Modules\Custody\Models\CustodyRecord;
use Modules\Custody\Models\CustodyReturn;

/**
 * @extends Factory<CustodyReturn>
 */
class CustodyReturnFactory extends Factory
{
    protected $model = CustodyReturn::class;

    public function definition(): array
    {
        return [
            'custody_record_id' => CustodyRecord::factory(),
            'quantity' => '1',
            'condition' => ReturnCondition::Good,
            'returned_at' => now(),
            'received_by_user_id' => null,
            'stock_movement_id' => null,
            'notes' => null,
        ];
    }

    public function damaged(): static
    {
        return $this->state(fn (): array => ['condition' => ReturnCondition::Damaged]);
    }
}
