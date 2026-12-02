<?php

declare(strict_types=1);

namespace Modules\Leave\Enums;

/** V53: what happens to an annual leave type's remaining days at year end. */
enum YearEndChoice: string
{
    case CarryOver = 'carry_over';
    case Payout = 'payout';
}
