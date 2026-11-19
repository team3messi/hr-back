<?php

namespace Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Custody\Models\CustodyRecord;
use Modules\Custody\Models\InventoryCount;
use Modules\Custody\Models\InventoryCountLine;

/**
 * @extends Factory<InventoryCountLine>
 */
class InventoryCountLineFactory extends Factory
{
    protected $model = InventoryCountLine::class;

    public function definition(): array
    {
        return [
            'inventory_count_id' => InventoryCount::factory(),
            'custody_record_id' => CustodyRecord::factory(),
            'expected_quantity' => '1',
            'counted_quantity' => null,
            'condition' => null,
            'note' => null,
        ];
    }
}
