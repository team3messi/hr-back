<?php

declare(strict_types=1);

namespace Modules\Leave\Enums;

enum LedgerKind: string
{
    case Opening = 'opening';
    case Accrual = 'accrual';
    case Grant = 'grant';
    case CarryOver = 'carry_over';
    case CarryOverForfeit = 'carry_over_forfeit';
    case Adjustment = 'adjustment';
    case CorrectionRefund = 'correction_refund';
    /** V53: the closed year's remaining days taken as a payout instead of carried over (year end, 31 December). */
    case Payout = 'payout';
}
