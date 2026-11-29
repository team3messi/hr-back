<?php

declare(strict_types=1);

namespace Modules\Custody\Actions;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Custody\Enums\CustodyStatus;
use Modules\Custody\Enums\ReturnCondition;
use Modules\Custody\Events\DamagedReturnRecorded;
use Modules\Custody\Models\CustodyRecord;
use Modules\Custody\Models\CustodyReturn;
use Modules\Custody\Services\CustodyRecords;
use Modules\Identity\Models\User;
use Modules\Requests\Services\AttachmentStore;
use Modules\Store\Enums\StockMovementType;
use Modules\Store\Services\Decimal;
use Modules\Store\Services\Quantity;
use Modules\Store\Services\StockLedger;

/**
 * The storekeeper records an item given back (K3, C1, C2): good → back to stock (a `return` movement, the serial
 * unit back in stock, through the StockLedger); damaged → not to stock, waiting for Administration's decision.
 * The receipt needs an attachment (proof, stored with the return; required by the endpoint, absent only for the internal dispute close). A part of a quantity can be returned; the record closes as `returned` when nothing is held any more.
 */
final readonly class ReturnCustody
{
    public function __construct(
        private CustodyRecords $records,
        private StockLedger $ledger,
        private AttachmentStore $attachments,
    ) {}

    public function handle(CustodyRecord $record, User $storekeeper, string $quantity, ReturnCondition $condition, ?string $notes, ?UploadedFile $proof = null): CustodyReturn
    {
        return DB::transaction(function () use ($record, $storekeeper, $quantity, $condition, $notes, $proof): CustodyReturn {
            $locked = $this->records->lockOpen($record);
            $quantity = Quantity::valid($locked->item, $quantity); // a whole number for counted units (422)
            $open = $this->records->openQuantity($locked);

            if (Decimal::cmp($quantity, '0') <= 0 || Decimal::cmp($quantity, $open) > 0) {
                throw ValidationException::withMessages(['quantity' => __('custody.quantity_exceeds_open', ['open' => $open])]);
            }

            $return = CustodyReturn::query()->create([
                'custody_record_id' => $locked->id,
                'quantity' => $quantity,
                'condition' => $condition,
                'returned_at' => now(),
                'received_by_user_id' => $storekeeper->id,
                'notes' => $notes,
            ]);

            if ($condition === ReturnCondition::Good) {
                $movement = $this->ledger->post($locked->item, StockMovementType::Return, $quantity, $storekeeper, array_filter([
                    'custody_record_id' => $locked->id,
                    'unit_id' => $locked->unit_id,
                ]), $notes);

                $return->update(['stock_movement_id' => $movement->id]);
            }

            if ($condition === ReturnCondition::Damaged) {
                $returnId = $return->id;
                DB::afterCommit(fn () => DamagedReturnRecorded::dispatch($returnId, $storekeeper->id));
            }

            if (Decimal::cmp($this->records->openQuantity($locked), '0') <= 0) {
                $this->records->close($locked, CustodyStatus::Returned, $storekeeper, $notes);
            }

            // Last, so a refused return never leaves a stored file behind.
            if ($proof !== null) {
                $this->attachments->store($return, $proof, $storekeeper);
            }

            return $return->refresh();
        });
    }
}
