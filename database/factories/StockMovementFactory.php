<?php

namespace Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Store\Enums\StockMovementType;
use Modules\Store\Models\StockMovement;
use Modules\Store\Models\StoreItem;

/**
 * A raw ledger row (does NOT change current_stock: use StockLedger::post() for real movements).
 *
 * @extends Factory<StockMovement>
 */
class StockMovementFactory extends Factory
{
    protected $model = StockMovement::class;

    public function definition(): array
    {
        return [
            'item_id' => StoreItem::factory(),
            'type' => StockMovementType::Receipt,
            'direction' => 1,
            'quantity' => '1',
            'balance_after' => '1',
            'occurred_at' => now(),
            'actor_user_id' => null,
            'reason' => null,
        ];
    }
}
