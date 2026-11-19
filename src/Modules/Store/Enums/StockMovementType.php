<?php

declare(strict_types=1);

namespace Modules\Store\Enums;

enum StockMovementType: string
{
    case Receipt = 'receipt';
    case Handover = 'handover';
    case Return = 'return';
    case AdjustmentIn = 'adjustment_in';
    case AdjustmentOut = 'adjustment_out';
    case WriteOff = 'write_off';

    /** +1 adds to the stock, -1 removes from it (matches the database CHECK). */
    public function direction(): int
    {
        return match ($this) {
            self::Receipt, self::Return, self::AdjustmentIn => 1,
            self::Handover, self::AdjustmentOut, self::WriteOff => -1,
        };
    }

    /** The status a serial unit gets after this movement. */
    public function unitStatus(): StoreUnitStatus
    {
        return match ($this) {
            self::Receipt, self::Return, self::AdjustmentIn => StoreUnitStatus::InStock,
            self::Handover => StoreUnitStatus::InCustody,
            self::AdjustmentOut, self::WriteOff => StoreUnitStatus::WrittenOff,
        };
    }
}
