<?php

namespace Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Store\Enums\StoreUnitStatus;
use Modules\Store\Models\StoreItem;
use Modules\Store\Models\StoreItemUnit;

/**
 * @extends Factory<StoreItemUnit>
 */
class StoreItemUnitFactory extends Factory
{
    protected $model = StoreItemUnit::class;

    public function definition(): array
    {
        return [
            'item_id' => StoreItem::factory()->serialized(),
            'serial_number' => fake()->unique()->bothify('SN-########'),
            'status' => StoreUnitStatus::InStock,
            'notes' => null,
        ];
    }

    public function inCustody(): static
    {
        return $this->state(['status' => StoreUnitStatus::InCustody]);
    }
}
