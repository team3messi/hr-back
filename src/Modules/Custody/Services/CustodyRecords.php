<?php

declare(strict_types=1);

namespace Modules\Custody\Services;

use Illuminate\Validation\ValidationException;
use Modules\Custody\Contracts\CustodyRegistry;
use Modules\Custody\Enums\CustodyCondition;
use Modules\Custody\Enums\CustodyStatus;
use Modules\Custody\Enums\HolderType;
use Modules\Custody\Models\CustodyRecord;
use Modules\Identity\Models\User;
use Modules\Store\Enums\RecipientType;
use Modules\Store\Models\HandoverLine;
use Modules\Store\Services\Decimal;

/**
 * The CustodyRegistry implementation, plus the open-quantity arithmetic used by returns and write-offs (exact
 * decimals with bcmath, scale 3, like the stock ledger).
 */
final class CustodyRecords implements CustodyRegistry
{
    public const int SCALE = 3;

    /** @param  array{condition?: CustodyCondition|null, serial?: string|null, notes?: string|null}  $details */
    public function open(HandoverLine $line, array $details = []): CustodyRecord
    {
        $handover = $line->handover;
        $toDepartment = $handover->recipient_type === RecipientType::Department;

        return CustodyRecord::query()->create([
            'item_id' => $line->item_id,
            'unit_id' => $line->unit_id,
            'quantity' => $line->quantity,
            'holder_type' => $toDepartment ? HolderType::Department : HolderType::Employee,
            'holder_employee_id' => $toDepartment ? null : $handover->recipient_employee_id,
            'holder_department_id' => $toDepartment ? $handover->recipient_department_id : null,
            'handover_line_id' => $line->id,
            'status' => CustodyStatus::Open,
            'opened_at' => $handover->handed_over_at,
            'room_id' => $toDepartment ? $handover->room_id : null,
            'condition' => $details['condition'] ?? null,
            'serial' => $details['serial'] ?? null,
            'notes' => $details['notes'] ?? null,
        ]);
    }

    public function close(CustodyRecord $record, CustodyStatus $status, ?User $by, ?string $reason): CustodyRecord
    {
        $locked = $this->lockOpen($record);

        $locked->update([
            'status' => $status,
            'closed_at' => now(),
            'closed_by_user_id' => $by?->id,
            'close_reason' => $reason,
        ]);

        return $locked;
    }

    /** Locks the record FOR UPDATE; 422 on `custody` when it is not open any more. */
    public function lockOpen(CustodyRecord $record): CustodyRecord
    {
        $locked = CustodyRecord::query()->lockForUpdate()->findOrFail($record->id);

        if (! $locked->isOpen()) {
            throw ValidationException::withMessages(['custody' => __('custody.not_open')]);
        }

        return $locked;
    }

    /**
     * Quantity still held: quantity − returned − written off (decimal string). Write-offs of a damaged RETURN
     * (custody_return_id set) are excluded: the return already took that quantity out of the holder's hands.
     */
    public function openQuantity(CustodyRecord $record): string
    {
        $returned = self::decimal($record->returns()->sum('quantity'));
        $writtenOff = self::decimal($record->writeOffs()->whereNull('custody_return_id')->sum('quantity'));

        return Decimal::sub(Decimal::sub(self::decimal($record->quantity), $returned), $writtenOff);
    }

    /** A database decimal (string / int / float / null) as a numeric string for bcmath. */
    public static function decimal(mixed $value): string
    {
        return is_numeric($value) ? number_format((float) $value, self::SCALE, '.', '') : '0';
    }
}
