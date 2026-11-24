<?php

declare(strict_types=1);

namespace Modules\Custody\Actions;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Custody\Enums\ReturnCondition;
use Modules\Custody\Events\DamagedReturnDecided;
use Modules\Custody\Models\CustodyRecord;
use Modules\Custody\Models\CustodyReturn;
use Modules\Custody\Models\CustodyWriteOff;
use Modules\Identity\Models\User;
use Modules\Store\Enums\StockMovementType;
use Modules\Store\Enums\StoreUnitStatus;
use Modules\Store\Services\StockLedger;

/**
 * Administration decides a DAMAGED return (K3, C2), once: `repaired` → back to stock (a `return` movement; a serial
 * unit back in stock); `written_off` → a custody write-off (no stock movement; a serial unit written off).
 */
final readonly class DecideDamagedReturn
{
    public const string REPAIRED = 'repaired';

    public const string WRITTEN_OFF = 'written_off';

    public function __construct(private StockLedger $ledger) {}

    public function handle(CustodyReturn $return, string $decision, User $admin, string $reason): CustodyReturn
    {
        return DB::transaction(function () use ($return, $decision, $admin, $reason): CustodyReturn {
            // Lock the custody record first (any status: a damaged return may have closed it), then the return,
            // so a decision never races a return / write-off on the same record.
            CustodyRecord::query()->whereKey($return->custody_record_id)->lockForUpdate()->firstOrFail();
            $locked = CustodyReturn::query()->lockForUpdate()->findOrFail($return->id);

            if ($locked->condition !== ReturnCondition::Damaged || $locked->decision !== null) {
                throw ValidationException::withMessages(['decision' => __('custody.not_awaiting_decision')]);
            }

            $record = $locked->record;
            $movementId = null;

            if ($decision === self::REPAIRED) {
                $movementId = $this->ledger->post($record->item, StockMovementType::Return, $locked->quantity, $admin, array_filter([
                    'custody_record_id' => $record->id,
                    'unit_id' => $record->unit_id,
                ]), $reason)->id;
            } else {
                CustodyWriteOff::query()->create([
                    'custody_record_id' => $record->id,
                    'custody_return_id' => $locked->id, // the return already reduced the open quantity
                    'item_id' => $record->item_id,
                    'quantity' => $locked->quantity,
                    'reason' => $reason,
                    'approved_by_user_id' => $admin->id,
                    'occurred_at' => now(),
                ]);

                if ($record->unit_id !== null) {
                    $this->ledger->markUnit($record->unit_id, StoreUnitStatus::WrittenOff, $admin);
                }
            }

            $locked->update([
                'decision' => $decision,
                'decided_by_user_id' => $admin->id,
                'decided_at' => now(),
                'stock_movement_id' => $movementId,
            ]);

            $returnId = $locked->id;
            DB::afterCommit(fn () => DamagedReturnDecided::dispatch($returnId, $admin->id));

            return $locked;
        });
    }
}
