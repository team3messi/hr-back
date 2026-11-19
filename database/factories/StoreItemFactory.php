<?php

namespace Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Store\Enums\StoreItemKind;
use Modules\Store\Enums\StoreUnit;
use Modules\Store\Models\StoreCategory;
use Modules\Store\Models\StoreItem;

/**
 * A consumable counted in pieces with no stock. current_stock is normally changed only by StockLedger;
 * withStock() sets it directly for test setup (no movement row).
 *
 * @extends Factory<StoreItem>
 */
class StoreItemFactory extends Factory
{
    protected $model = StoreItem::class;

    public function definition(): array
    {
        return [
            'category_id' => StoreCategory::factory(),
            'code' => fake()->unique()->bothify('ITM-####??'),
            'name_ar' => 'مادة '.fake()->unique()->numerify('#####'),
            'name_en' => fake()->unique()->lexify('Item ?????'),
            'description' => null,
            'unit' => StoreUnit::Piece,
            'kind' => StoreItemKind::Consumable,
            'track_serials' => false,
            'min_stock' => '0',
            'is_active' => true,
        ];
    }

    public function returnable(): static
    {
        return $this->state(['kind' => StoreItemKind::Returnable]);
    }

    /** A returnable item whose units are tracked by serial number (K4). */
    public function serialized(): static
    {
        return $this->state(['kind' => StoreItemKind::Returnable, 'track_serials' => true]);
    }

    public function unit(StoreUnit $unit): static
    {
        return $this->state(['unit' => $unit]);
    }

    /** Test setup only: sets the cached balance without a movement. */
    public function withStock(string $quantity): static
    {
        return $this->afterCreating(function (StoreItem $item) use ($quantity): void {
            $item->forceFill(['current_stock' => $quantity])->save();
        });
    }
}
