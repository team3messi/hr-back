<?php

declare(strict_types=1);

namespace Modules\Custody\Actions;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Custody\Enums\CustodyStatus;
use Modules\Custody\Models\CustodyRecord;
use Modules\Custody\Models\CustodyWriteOff;
use Modules\Custody\Services\CustodyRecords;
use Modules\Identity\Models\User;
use Modules\Store\Enums\StoreUnitStatus;
use Modules\Store\Services\Decimal;
use Modules\Store\Services\Quantity;
use Modules\Store\Services\StockLedger;

/**
 * Administration writes off (part of) an open custody, e.g. a lost item (K3, K8): reason required, no stock
 * movement (the item already left the stock), a serial unit becomes written off, no financial charge. The record
 * closes as `written_off` when nothing is held any more.
 */
final readonly class WriteOffCustody
{
    public function __construct(
        private CustodyRecords $records,
        private StockLedger $ledger,
    ) {}

    public function handle(CustodyRecord $record, User $admin, string $quantity, string $reason): CustodyWriteOff
    {
        return DB::transaction(function () use ($record, $admin, $quantity, $reason): CustodyWriteOff {
            $locked = $this->records->lockOpen($record);
            $quantity = Quantity::valid($locked->item, $quantity); // a whole number for counted units (422)
            $open = $this->records->openQuantity($locked);

            if (Decimal::cmp($quantity, '0') <= 0 || Decimal::cmp($quantity, $open) > 0) {
                throw ValidationException::withMessages(['quantity' => __('custody.quantity_exceeds_open', ['open' => $open])]);
            }

            $writeOff = CustodyWriteOff::query()->create([
                'custody_record_id' => $locked->id,
                'item_id' => $locked->item_id,
                'quantity' => $quantity,
                'reason' => $reason,
                'approved_by_user_id' => $admin->id,
                'occurred_at' => now(),
            ]);

            if ($locked->unit_id !== null) {
                $this->ledger->markUnit($locked->unit_id, StoreUnitStatus::WrittenOff, $admin);
            }

            if (Decimal::cmp($this->records->openQuantity($locked), '0') <= 0) {
                $this->records->close($locked, CustodyStatus::WrittenOff, $admin, $reason);
            }

            return $writeOff;
        });
    }
}
