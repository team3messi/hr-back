<?php

declare(strict_types=1);

namespace Modules\Store\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use LogicException;
use Modules\Identity\Models\User;
use Modules\Store\Enums\StockMovementType;
use Modules\Store\Enums\StoreUnitStatus;
use Modules\Store\Events\StockBelowMinimum;
use Modules\Store\Models\StockMovement;
use Modules\Store\Models\StoreItem;
use Modules\Store\Models\StoreItemUnit;

/**
 * The ONLY writer of stock (K6, ST2). Inside the caller's transaction: locks the item row FOR UPDATE, refuses a
 * balance below zero (422 `quantity`; a database CHECK is the backstop), appends the movement with balance_after,
 * updates the cached current_stock, and moves a serial unit to the status that follows the movement
 * (receipt / return / adjustment_in → in_stock, handover → in_custody, adjustment_out / write_off → written_off).
 *
 * Low stock (K6): when the balance drops below min_stock, StockBelowMinimum is dispatched after commit, once per
 * crossing (below_min_alerted); the flag resets when the balance is back at or above the minimum.
 *
 * Several items in one operation: call lockItems() first, so rows are always locked in id order (no deadlocks).
 */
final class StockLedger
{
    /** @var list<string> refs accepted by post() */
    private const array REFS = ['item_request_id', 'handover_id', 'custody_record_id', 'inventory_count_id', 'unit_id', 'supplier', 'reference_no', 'store_import_id', 'occurred_on'];

    /** @param  list<string>  $itemIds */
    public function lockItems(array $itemIds): void
    {
        $this->assertInTransaction();
        $ids = array_values(array_unique($itemIds));
        sort($ids);

        if ($ids !== []) {
            StoreItem::query()->withTrashed()->whereKey($ids)->orderBy('id')->lockForUpdate()->get(['id']);
        }
    }

    /**
     * @param  string  $quantity  decimal string > 0
     * @param  array<string, string|null>  $refs  see REFS
     */
    public function post(StoreItem $item, StockMovementType $type, string $quantity, ?User $actor, array $refs = [], ?string $reason = null): StockMovement
    {
        $this->assertInTransaction();

        if (array_diff(array_keys($refs), self::REFS) !== []) {
            throw new LogicException('Unknown stock movement reference: '.implode(', ', array_diff(array_keys($refs), self::REFS)));
        }

        $locked = StoreItem::query()->withTrashed()->whereKey($item->id)->lockForUpdate()->firstOrFail();
        $quantity = Quantity::valid($locked, $quantity);
        $balance = $type->direction() > 0
            ? Decimal::add($locked->current_stock, $quantity)
            : Decimal::sub($locked->current_stock, $quantity);

        if (Decimal::cmp($balance, '0') < 0) {
            throw ValidationException::withMessages(['quantity' => __('store.insufficient_stock', [
                'item' => $locked->name,
                'available' => Decimal::display($locked->current_stock),
            ])]);
        }

        $unitId = $refs['unit_id'] ?? null;

        if ($unitId !== null) {
            $this->moveUnit($locked, $unitId, $type);
        }

        $movement = StockMovement::query()->create([
            ...array_filter($refs, fn (?string $v): bool => $v !== null),
            'item_id' => $locked->id,
            'type' => $type,
            'direction' => $type->direction(),
            'quantity' => $quantity,
            'balance_after' => $balance,
            'occurred_at' => now(),
            'actor_user_id' => $actor?->id,
            'reason' => $reason,
        ]);

        $below = Decimal::cmp($balance, $locked->min_stock) < 0;
        $alert = $below && ! $locked->below_min_alerted;

        $locked->forceFill([
            'current_stock' => $balance,
            'below_min_alerted' => $below && ($locked->below_min_alerted || $alert),
        ])->save();

        if ($alert) {
            StockBelowMinimum::dispatch($locked->id, $balance, $locked->min_stock);
        }

        $item->setRawAttributes($locked->getAttributes(), true);

        return $movement;
    }

    /**
     * Changes a serial unit's status WITHOUT a stock movement (e.g. written off from custody: it already left the
     * stock). Locks the unit; the change is audited (StoreItemUnit is Auditable).
     */
    public function markUnit(string $unitId, StoreUnitStatus $status, ?User $actor = null): void
    {
        $this->assertInTransaction();
        $unit = StoreItemUnit::query()->whereKey($unitId)->lockForUpdate()->firstOrFail();
        $unit->forceFill(['status' => $status])->save();
    }

    private function moveUnit(StoreItem $item, string $unitId, StockMovementType $type): void
    {
        $unit = StoreItemUnit::query()->whereKey($unitId)->where('item_id', $item->id)->lockForUpdate()->first();

        if (! $unit instanceof StoreItemUnit) {
            throw ValidationException::withMessages(['unit_ids' => __('store.unit_not_of_item')]);
        }

        $expected = match ($type) {
            StockMovementType::Handover, StockMovementType::AdjustmentOut, StockMovementType::WriteOff => StoreUnitStatus::InStock,
            StockMovementType::Return => StoreUnitStatus::InCustody,
            // A unit (re-)enters the stock only from outside it: new units are created written_off first.
            StockMovementType::Receipt, StockMovementType::AdjustmentIn => StoreUnitStatus::WrittenOff,
        };

        if ($unit->status !== $expected) {
            throw ValidationException::withMessages(['unit_ids' => __('store.unit_wrong_status', ['serial' => $unit->serial_number])]);
        }

        $unit->forceFill(['status' => $type->unitStatus()])->save();
    }

    private function assertInTransaction(): void
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('StockLedger must run inside a database transaction.');
        }
    }
}
