<?php

declare(strict_types=1);

namespace Modules\Store\Actions;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Identity\Models\User;
use Modules\Store\Enums\StockMovementType;
use Modules\Store\Enums\StoreUnitStatus;
use Modules\Store\Models\StockMovement;
use Modules\Store\Models\StoreItem;
use Modules\Store\Models\StoreItemUnit;
use Modules\Store\Services\Decimal;
use Modules\Store\Services\Quantity;
use Modules\Store\Services\StockLedger;

/**
 * Stock-in (receipt, K6): the quantity, optional supplier and reference. A serial-tracked item lists the new serial
 * numbers (one unit each, their count = the quantity); duplicates of existing serials are refused.
 * Also used for adjustment_in (Administration count corrections, reason required).
 */
final readonly class ReceiveStock
{
    public function __construct(private StockLedger $ledger) {}

    /**
     * @param  list<string>  $serials
     * @return list<StockMovement>
     */
    public function handle(StoreItem $item, string $quantity, array $serials, User $actor, StockMovementType $type = StockMovementType::Receipt, ?string $supplier = null, ?string $reference = null, ?string $reason = null): array
    {
        $quantity = Quantity::valid($item, $quantity);
        $serials = array_values(array_unique(array_map('trim', $serials)));

        if ($item->track_serials && Decimal::cmp(sprintf('%d', count($serials)), $quantity) !== 0) {
            throw ValidationException::withMessages(['serial_numbers' => __('store.serials_count_mismatch')]);
        }

        if (! $item->track_serials && $serials !== []) {
            throw ValidationException::withMessages(['serial_numbers' => __('store.units_not_tracked')]);
        }

        return DB::transaction(function () use ($item, $quantity, $serials, $actor, $type, $supplier, $reference, $reason): array {
            $refs = array_filter(['supplier' => $supplier, 'reference_no' => $reference], fn (?string $v): bool => $v !== null);

            if (! $item->track_serials) {
                return [$this->ledger->post($item, $type, $quantity, $actor, $refs, $reason)];
            }

            $this->ledger->lockItems([$item->id]);
            $existing = StoreItemUnit::query()->where('item_id', $item->id)->whereIn('serial_number', $serials)->pluck('serial_number')->all();

            if ($existing !== []) {
                throw ValidationException::withMessages(['serial_numbers' => __('store.serials_exist', ['serials' => implode(', ', $existing)])]);
            }

            $movements = [];

            foreach ($serials as $serial) {
                // Created out of stock; the movement brings it in (receipt / adjustment_in → in_stock).
                $unit = StoreItemUnit::query()->create(['item_id' => $item->id, 'serial_number' => $serial, 'status' => StoreUnitStatus::WrittenOff]);
                $movements[] = $this->ledger->post($item, $type, '1', $actor, [...$refs, 'unit_id' => $unit->id], $reason);
            }

            return $movements;
        });
    }
}
