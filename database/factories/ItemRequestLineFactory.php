<?php

namespace Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Store\Models\ItemRequest;
use Modules\Store\Models\ItemRequestLine;
use Modules\Store\Models\StoreItem;

/**
 * @extends Factory<ItemRequestLine>
 */
class ItemRequestLineFactory extends Factory
{
    protected $model = ItemRequestLine::class;

    public function definition(): array
    {
        return [
            'item_request_id' => ItemRequest::factory(),
            'item_id' => StoreItem::factory(),
            'quantity_requested' => '1',
            'quantity_approved' => null,
            'quantity_handed_over' => '0',
            'approval_note' => null,
        ];
    }
}
