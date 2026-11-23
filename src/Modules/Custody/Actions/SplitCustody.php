<?php

declare(strict_types=1);

namespace Modules\Custody\Actions;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Custody\Enums\CustodyCondition;
use Modules\Custody\Enums\HolderType;
use Modules\Custody\Models\CustodyRecord;
use Modules\Custody\Services\CustodyRecords;
use Modules\Identity\Models\User;
use Modules\Shared\Enums\AuditAction;
use Modules\Shared\Services\AuditLogger;
use Modules\Store\Services\Decimal;
use Modules\Store\Services\Quantity;

/**
 * R5: splits department (room) custody by condition (4 chairs: 3 used, 1 damaged). Locks the open record; $quantity
 * (0 < q < the whole) moves to a NEW record with $condition, same item / holder / room / handover line / opened_at;
 * the original keeps the rest. Only a whole record (nothing returned or written off) without a serial unit.
 * Audited: the two record changes (Auditable) and one custody_split entry naming both records.
 */
final readonly class SplitCustody
{
    public function __construct(
        private CustodyRecords $records,
        private AuditLogger $audit,
    ) {}

    /** @return CustodyRecord the new record (the original is updated in place) */
    public function handle(CustodyRecord $record, CustodyCondition $condition, string $quantity, User $actor): CustodyRecord
    {
        return DB::transaction(function () use ($record, $condition, $quantity, $actor): CustodyRecord {
            $locked = $this->records->lockOpen($record);
            $whole = CustodyRecords::decimal($locked->quantity);

            if ($locked->holder_type !== HolderType::Department || $locked->unit_id !== null) {
                throw ValidationException::withMessages(['custody' => __('custody.split_not_room_custody')]);
            }

            if (Decimal::cmp($this->records->openQuantity($locked), $whole) !== 0) {
                throw ValidationException::withMessages(['custody' => __('custody.split_partial')]);
            }

            $quantity = Quantity::valid($locked->item, $quantity, 'quantity');

            if (Decimal::cmp($quantity, $whole) >= 0) {
                throw ValidationException::withMessages(['quantity' => __('custody.split_quantity', ['max' => Decimal::display($whole)])]);
            }

            if ($locked->condition === $condition) {
                throw ValidationException::withMessages(['condition' => __('custody.split_same_condition')]);
            }

            $locked->update(['quantity' => Decimal::sub($whole, $quantity)]);

            $split = $locked->replicate(['id', 'created_at', 'updated_at']);
            $split->fill(['quantity' => $quantity, 'condition' => $condition])->save();

            $this->audit->record(AuditAction::Updated, $locked, meta: [
                'operation' => 'custody_split',
                'custody_record_id' => $locked->id,
                'new_custody_record_id' => $split->id,
                'quantity' => $quantity,
                'condition' => $condition->value,
            ], actorUserId: $actor->id);

            return $split;
        });
    }
}
