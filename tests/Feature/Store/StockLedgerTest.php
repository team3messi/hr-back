<?php

declare(strict_types=1);

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Validation\ValidationException;
use Modules\Store\Enums\StockMovementType;
use Modules\Store\Enums\StoreUnit;
use Modules\Store\Enums\StoreUnitStatus;
use Modules\Store\Events\StockBelowMinimum;
use Modules\Store\Models\StockMovement;
use Modules\Store\Models\StoreItem;
use Modules\Store\Models\StoreItemUnit;
use Modules\Store\Services\StockLedger;

require_once __DIR__.'/StoreHelpers.php';

beforeEach(function () {
    stSetup();
    $this->ledger = app(StockLedger::class);
});

function stPost(StoreItem $item, StockMovementType $type, string $quantity, array $refs = []): StockMovement
{
    return DB::transaction(fn () => app(StockLedger::class)->post($item, $type, $quantity, null, $refs, 'test'));
}

it('posts movements with the balance after and keeps the cached stock in step', function () {
    $item = StoreItem::factory()->create();

    stPost($item, StockMovementType::Receipt, '10');
    $out = stPost($item, StockMovementType::AdjustmentOut, '3');

    expect($out)->direction->toBe(-1)->balance_after->toBe('7.000')
        ->and($item->fresh()?->current_stock)->toBe('7.000')
        ->and(StockMovement::query()->count())->toBe(2);
});

it('never lets the stock go below zero (ST2)', function () {
    $item = StoreItem::factory()->create();
    stPost($item, StockMovementType::Receipt, '2');

    expect(fn () => stPost($item, StockMovementType::Handover, '3'))->toThrow(ValidationException::class)
        ->and($item->fresh()?->current_stock)->toBe('2.000')
        ->and(fn () => DB::table('store_items')->where('id', $item->id)->update(['current_stock' => -1]))->toThrow(QueryException::class);
});

it('takes whole numbers for counted units and up to 3 decimals for kg / litre / metre (K4)', function () {
    $pieces = StoreItem::factory()->create();
    $litres = StoreItem::factory()->unit(StoreUnit::Litre)->create();

    expect(fn () => stPost($pieces, StockMovementType::Receipt, '1.5'))->toThrow(ValidationException::class)
        ->and(stPost($litres, StockMovementType::Receipt, '1.255')->quantity)->toBe('1.255')
        ->and(fn () => stPost($litres, StockMovementType::Receipt, '1.2555'))->toThrow(ValidationException::class)
        ->and(fn () => stPost($litres, StockMovementType::Receipt, '0'))->toThrow(ValidationException::class);
});

it('alerts once each time the stock drops below the minimum (K6)', function () {
    Event::fake([StockBelowMinimum::class]);
    $item = StoreItem::factory()->create(['min_stock' => '5']);
    stPost($item, StockMovementType::Receipt, '10');

    stPost($item, StockMovementType::Handover, '6'); // 4 < 5: alert
    stPost($item, StockMovementType::Handover, '1'); // still below: no second alert
    Event::assertDispatchedTimes(StockBelowMinimum::class, 1);

    stPost($item, StockMovementType::Receipt, '10'); // back above: flag reset
    expect($item->fresh()?->below_min_alerted)->toBeFalse();
    stPost($item, StockMovementType::Handover, '10'); // 3 < 5 again
    Event::assertDispatchedTimes(StockBelowMinimum::class, 2);
    Event::assertDispatched(StockBelowMinimum::class, fn (StockBelowMinimum $e): bool => $e->itemId === $item->id && $e->currentStock === '3.000' && $e->minStock === '5.000');
});

it('moves serial units with their movements and marks units without one', function () {
    $item = StoreItem::factory()->serialized()->create();
    $unit = StoreItemUnit::factory()->create(['item_id' => $item->id, 'status' => StoreUnitStatus::WrittenOff]);

    stPost($item, StockMovementType::Receipt, '1', ['unit_id' => $unit->id]);
    expect($unit->fresh()?->status)->toBe(StoreUnitStatus::InStock);

    stPost($item, StockMovementType::Handover, '1', ['unit_id' => $unit->id]);
    expect($unit->fresh()?->status)->toBe(StoreUnitStatus::InCustody)
        ->and(fn () => stPost($item, StockMovementType::Handover, '1', ['unit_id' => $unit->id]))->toThrow(ValidationException::class);

    DB::transaction(fn () => app(StockLedger::class)->markUnit($unit->id, StoreUnitStatus::WrittenOff));
    expect($unit->fresh()?->status)->toBe(StoreUnitStatus::WrittenOff);
});

it('keeps the ledger append-only and requires a transaction', function () {
    $item = StoreItem::factory()->create();
    $movement = stPost($item, StockMovementType::Receipt, '1');

    expect(fn () => $movement->update(['quantity' => '2']))->toThrow(LogicException::class)
        ->and(fn () => DB::table('stock_movements')->where('id', $movement->id)->delete())->toThrow(QueryException::class);
});

it('locks the item rows FOR UPDATE in id order before changing the stock (no double spending)', function () {
    $a = StoreItem::factory()->create();
    $b = StoreItem::factory()->create();
    stPost($a, StockMovementType::Receipt, '5');
    $locks = [];
    DB::listen(function ($query) use (&$locks): void {
        if (str_contains($query->sql, 'store_items') && str_contains($query->sql, 'for update')) {
            $locks[] = $query->sql;
        }
    });

    DB::transaction(function () use ($a, $b): void {
        app(StockLedger::class)->lockItems([$b->id, $a->id]);
        app(StockLedger::class)->post($a, StockMovementType::Handover, '1', null);
    });

    expect($locks)->not->toBeEmpty()
        ->and($locks[0])->toContain('order by "id"')
        ->and($a->fresh()?->current_stock)->toBe('4.000');
});
