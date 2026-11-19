<?php

namespace Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Store\Models\Handover;
use Modules\Store\Models\HandoverLine;
use Modules\Store\Models\StoreItem;

/**
 * @extends Factory<HandoverLine>
 */
class HandoverLineFactory extends Factory
{
    protected $model = HandoverLine::class;

    public function definition(): array
    {
        return [
            'handover_id' => Handover::factory(),
            'item_id' => StoreItem::factory()->returnable(),
            'unit_id' => null,
            'quantity' => '1',
            'stock_movement_id' => null,
        ];
    }
}
