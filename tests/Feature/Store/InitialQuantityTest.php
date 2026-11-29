<?php

declare(strict_types=1);

use Laravel\Sanctum\Sanctum;
use Modules\Store\Models\StockMovement;
use Modules\Store\Models\StoreCategory;
use Modules\Store\Models\StoreItem;

require_once __DIR__.'/StoreHelpers.php';

/*
| V43: POST store/items may carry an opening quantity, put in stock in the same step (all or nothing).
*/

beforeEach(function () {
    $this->s = stSetup();
    $this->category = StoreCategory::factory()->create()->id;
});

function newItem(array $extra = []): array
{
    return ['category_id' => test()->category, 'name_ar' => 'ورق '.uniqid(), 'unit' => 'piece', 'kind' => 'consumable', ...$extra];
}

it('puts the opening quantity in stock as a receipt for the storekeeper', function () {
    Sanctum::actingAs($this->s['keeper']);

    $id = $this->postJson('/api/v1/store/items', newItem(['initial_quantity' => 12]))
        ->assertCreated()->assertJsonPath('data.current_stock', '12')->json('data.id');

    expect(StockMovement::query()->where('item_id', $id)->sole()->type->value)->toBe('receipt');
});

it('records it as an adjustment in with a reason for HR', function () {
    Sanctum::actingAs($this->s['hr']);

    $id = $this->postJson('/api/v1/store/items', newItem(['initial_quantity' => '5']))->assertCreated()->json('data.id');
    $movement = StockMovement::query()->where('item_id', $id)->sole();

    expect($movement->type->value)->toBe('adjustment_in')
        ->and($movement->reason)->toBe(__('store.initial_stock_reason'));
});

it('creates nothing when the opening quantity is refused', function () {
    Sanctum::actingAs($this->s['keeper']);
    $name = 'حاسبة '.uniqid();

    $this->postJson('/api/v1/store/items', newItem([
        'name_ar' => $name, 'kind' => 'returnable', 'track_serials' => true,
        'initial_quantity' => 2, 'initial_serial_numbers' => ['S-1'],
    ]))->assertUnprocessable()->assertJsonValidationErrors('initial_serial_numbers');

    expect(StoreItem::query()->where('name_ar', $name)->exists())->toBeFalse();
});

it('keeps zero or no quantity as before', function () {
    Sanctum::actingAs($this->s['keeper']);

    $id = $this->postJson('/api/v1/store/items', newItem(['initial_quantity' => 0]))->assertCreated()->json('data.id');

    expect(StockMovement::query()->where('item_id', $id)->exists())->toBeFalse();
});
