<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Modules\Custody\Models\CustodyWriteOff;
use Modules\Store\Enums\StockMovementType;
use Modules\Store\Enums\StoreUnitStatus;
use Modules\Store\Models\StoreCategory;
use Modules\Store\Models\StoreItem;
use Modules\Store\Models\StoreItemUnit;
use Modules\Store\Services\StockLedger;

require_once __DIR__.'/StoreHelpers.php';

beforeEach(function () {
    $this->s = stSetup();
});

describe('catalog (K4, K11)', function () {
    it('shows everyone the availability, and quantities to store.view_all only', function () {
        $item = StoreItem::factory()->create(['name_ar' => 'ورق A4', 'min_stock' => '10']);
        stStock($item, '4');
        StoreItem::factory()->create(['name_ar' => 'قلم']);

        Sanctum::actingAs($this->s['user']);
        $row = collect($this->getJson('/api/v1/store/items')->assertOk()->json('data'))->firstWhere('id', $item->id);
        expect($row)->toHaveKey('availability', 'available')->not->toHaveKey('current_stock')->not->toHaveKey('min_stock');

        foreach ([$this->s['keeper'], $this->s['admin'], $this->s['hr']] as $viewer) {
            Sanctum::actingAs($viewer);
            $this->getJson("/api/v1/store/items/{$item->id}")->assertOk()->assertJsonPath('data.current_stock', '4')->assertJsonPath('data.below_min', true);
        }

        $this->getJson('/api/v1/store/items?below_min=1')->assertOk()->assertJsonCount(1, 'data');
        $this->getJson('/api/v1/store/items?search=A4')->assertOk()->assertJsonCount(1, 'data');
    });

    it('shows the delivered quantity (handed over, not returned) and the total to store.view_all only', function () {
        $item = StoreItem::factory()->create(['name_ar' => 'ورق A4']);
        stStock($item, '15');
        DB::transaction(function () use ($item): void {
            app(StockLedger::class)->post($item, StockMovementType::Handover, '10', null);
            app(StockLedger::class)->post($item, StockMovementType::Return, '2', null);
        });

        Sanctum::actingAs($this->s['keeper']);
        $this->getJson("/api/v1/store/items/{$item->id}")->assertOk()
            ->assertJsonPath('data.current_stock', '7')->assertJsonPath('data.delivered_quantity', '8')->assertJsonPath('data.total_quantity', '15');
        $row = collect($this->getJson('/api/v1/store/items')->assertOk()->json('data'))->firstWhere('id', $item->id);
        expect($row['delivered_quantity'])->toBe('8');

        Sanctum::actingAs($this->s['user']);
        $this->getJson("/api/v1/store/items/{$item->id}")->assertOk()->assertJsonMissingPath('data.delivered_quantity')->assertJsonMissingPath('data.total_quantity');
    });

    it('lets the storekeeper and administration manage the catalog, nobody else', function () {
        foreach ([$this->s['keeper'], $this->s['admin']] as $user) {
            Sanctum::actingAs($user);
            $category = $this->postJson('/api/v1/store/categories', ['name_ar' => 'قرطاسية '.$user->id])->assertCreated()->json('data.id');
            $this->postJson('/api/v1/store/items', ['category_id' => $category, 'name_ar' => 'حاسبة '.$user->id, 'unit' => 'piece', 'kind' => 'returnable', 'track_serials' => true, 'min_stock' => 2])
                ->assertCreated()->assertJsonPath('data.track_serials', true)->assertJsonPath('data.min_stock', '2');
        }

        foreach ([$this->s['user'], $this->s['managerUser']] as $user) {
            Sanctum::actingAs($user);
            $this->postJson('/api/v1/store/categories', ['name_ar' => 'x'])->assertForbidden();
            $this->patchJson('/api/v1/store/items/'.StoreItem::factory()->create()->id, ['name_ar' => 'x'])->assertForbidden();
        }
    });

    it('allows serial tracking for returnable items only and locks unit / kind / serials after movements', function () {
        Sanctum::actingAs($this->s['keeper']);
        $category = StoreCategory::factory()->create();

        $this->postJson('/api/v1/store/items', ['category_id' => $category->id, 'name_ar' => 'ماء', 'unit' => 'litre', 'kind' => 'consumable', 'track_serials' => true])
            ->assertUnprocessable()->assertJsonValidationErrors('track_serials');
        $this->postJson('/api/v1/store/items', ['category_id' => $category->id, 'name_ar' => 'ماء', 'unit' => 'gallon', 'kind' => 'consumable'])
            ->assertUnprocessable()->assertJsonValidationErrors('unit');

        $item = StoreItem::factory()->create();
        stStock($item, '1');
        $this->patchJson("/api/v1/store/items/{$item->id}", ['unit' => 'box'])->assertUnprocessable()->assertJsonValidationErrors('unit');
        $this->patchJson("/api/v1/store/items/{$item->id}", ['min_stock' => '3', 'name_en' => 'Paper'])->assertOk()->assertJsonPath('data.min_stock', '3');
    });
});

describe('stock operations (K6, K8)', function () {
    it('lets the storekeeper receive stock, with serials for tracked items', function () {
        $item = StoreItem::factory()->create();
        $laptop = StoreItem::factory()->serialized()->create();
        Sanctum::actingAs($this->s['keeper']);

        $this->postJson('/api/v1/store/receipts', ['item_id' => $item->id, 'quantity' => 12, 'supplier' => 'ACME', 'reference_no' => 'INV-1'])
            ->assertCreated()->assertJsonPath('data.0.balance_after', '12')->assertJsonPath('data.0.supplier', 'ACME');
        $this->postJson('/api/v1/store/receipts', ['item_id' => $laptop->id, 'quantity' => 2, 'serial_numbers' => ['SN-1']])
            ->assertUnprocessable()->assertJsonValidationErrors('serial_numbers');
        $this->postJson('/api/v1/store/receipts', ['item_id' => $laptop->id, 'quantity' => 2, 'serial_numbers' => ['SN-1', 'SN-2']])
            ->assertCreated()->assertJsonCount(2, 'data');
        $this->postJson('/api/v1/store/receipts', ['item_id' => $laptop->id, 'quantity' => 1, 'serial_numbers' => ['SN-1']])
            ->assertUnprocessable()->assertJsonValidationErrors('serial_numbers');

        expect($laptop->fresh()?->current_stock)->toBe('2.000')
            ->and(StoreItemUnit::query()->where('item_id', $laptop->id)->where('status', StoreUnitStatus::InStock)->count())->toBe(2);

        Sanctum::actingAs($this->s['admin']);
        $this->postJson('/api/v1/store/receipts', ['item_id' => $item->id, 'quantity' => 1])->assertForbidden();
    });

    it('lets administration adjust the stock with a reason, never below zero', function () {
        $item = StoreItem::factory()->create();
        stStock($item, '5');
        Sanctum::actingAs($this->s['admin']);

        $this->postJson('/api/v1/store/adjustments', ['item_id' => $item->id, 'direction' => 'out', 'quantity' => 2])
            ->assertUnprocessable()->assertJsonValidationErrors('reason');
        $this->postJson('/api/v1/store/adjustments', ['item_id' => $item->id, 'direction' => 'out', 'quantity' => 6, 'reason' => 'Count'])
            ->assertUnprocessable()->assertJsonValidationErrors('quantity');
        $this->postJson('/api/v1/store/adjustments', ['item_id' => $item->id, 'direction' => 'out', 'quantity' => 2, 'reason' => 'Count'])
            ->assertCreated()->assertJsonPath('data.0.type', 'adjustment_out')->assertJsonPath('data.0.balance_after', '3');
        $this->postJson('/api/v1/store/adjustments', ['item_id' => $item->id, 'direction' => 'in', 'quantity' => 1, 'reason' => 'Found'])
            ->assertCreated()->assertJsonPath('data.0.balance_after', '4');

        Sanctum::actingAs($this->s['keeper']);
        $this->postJson('/api/v1/store/adjustments', ['item_id' => $item->id, 'direction' => 'in', 'quantity' => 1, 'reason' => 'x'])->assertForbidden();
    });

    it('writes serial units off the stock: written_off units and a write-off record', function () {
        $laptop = StoreItem::factory()->serialized()->create();
        Sanctum::actingAs($this->s['keeper']);
        $this->postJson('/api/v1/store/receipts', ['item_id' => $laptop->id, 'quantity' => 2, 'serial_numbers' => ['SN-A', 'SN-B']])->assertCreated();
        $unit = StoreItemUnit::query()->where('serial_number', 'SN-A')->sole();

        $this->postJson('/api/v1/store/write-offs', ['item_id' => $laptop->id, 'quantity' => 1, 'unit_ids' => [$unit->id], 'reason' => 'Broken'])->assertForbidden();

        Sanctum::actingAs($this->s['admin']);
        $this->postJson('/api/v1/store/write-offs', ['item_id' => $laptop->id, 'quantity' => 1, 'unit_ids' => [$unit->id], 'reason' => 'Broken'])
            ->assertCreated()->assertJsonPath('data.0.type', 'write_off');

        expect($unit->fresh()?->status)->toBe(StoreUnitStatus::WrittenOff)
            ->and($laptop->fresh()?->current_stock)->toBe('1.000')
            ->and(CustodyWriteOff::query()->sole())->custody_record_id->toBeNull()->reason->toBe('Broken');
    });

    it('lists units and movements for store.view_all only', function () {
        $item = StoreItem::factory()->create();
        stStock($item, '3');

        Sanctum::actingAs($this->s['hr']);
        $this->getJson("/api/v1/store/items/{$item->id}/movements")->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.type', 'receipt');

        Sanctum::actingAs($this->s['user']);
        $this->getJson("/api/v1/store/items/{$item->id}/movements")->assertForbidden();
        $this->getJson("/api/v1/store/items/{$item->id}/units")->assertForbidden();
    });
});
