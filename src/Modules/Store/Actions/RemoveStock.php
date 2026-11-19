<?php

declare(strict_types=1);

namespace Modules\Store\Actions;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Custody\Models\CustodyWriteOff;
use Modules\Identity\Models\User;
use Modules\Store\Enums\StockMovementType;
use Modules\Store\Models\StockMovement;
use Modules\Store\Models\StoreItem;
use Modules\Store\Services\Decimal;
use Modules\Store\Services\Quantity;
use Modules\Store\Services\StockLedger;

/**
 * Takes stock out without a handover, reason required: adjustment_out (Administration count correction, K6) or a
 * write-off FROM STOCK (Administration, K8: also recorded in custody_write_offs without a custody record).
 * Serial-tracked items name the units (their count = the quantity); those units become written_off.
 */
final readonly class RemoveStock
{
    public function __construct(private StockLedger $ledger) {}

    /**
     * @param  list<string>  $unitIds
     * @return list<StockMovement>
     */
    public function handle(StoreItem $item, StockMovementType $type, string $quantity, array $unitIds, string $reason, User $actor): array
    {
        $quantity = Quantity::valid($item, $quantity);
        $unitIds = array_values(array_unique($unitIds));

        if ($item->track_serials && Decimal::cmp(sprintf('%d', count($unitIds)), $quantity) !== 0) {
            throw ValidationException::withMessages(['unit_ids' => __('store.units_count_mismatch')]);
        }

        if (! $item->track_serials && $unitIds !== []) {
            throw ValidationException::withMessages(['unit_ids' => __('store.units_not_tracked')]);
        }

        return DB::transaction(function () use ($item, $type, $quantity, $unitIds, $reason, $actor): array {
            $this->ledger->lockItems([$item->id]);
            $parts = $item->track_serials ? array_map(fn (string $id): array => ['1', $id], $unitIds) : [[$quantity, null]];
            $movements = [];

            foreach ($parts as [$part, $unitId]) {
                $movement = $this->ledger->post($item, $type, $part, $actor, $unitId === null ? [] : ['unit_id' => $unitId], $reason);
                $movements[] = $movement;

                if ($type === StockMovementType::WriteOff) {
                    CustodyWriteOff::query()->create([
                        'custody_record_id' => null,
                        'item_id' => $item->id,
                        'quantity' => $part,
                        'reason' => $reason,
                        'approved_by_user_id' => $actor->id,
                        'occurred_at' => now(),
                        'stock_movement_id' => $movement->id,
                    ]);
                }
            }

            return $movements;
        });
    }
}
