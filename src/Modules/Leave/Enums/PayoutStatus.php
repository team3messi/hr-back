<?php

declare(strict_types=1);

namespace Modules\Leave\Enums;

/** V53: a year-end payout waits for HR; a rejected payout is carried over instead. */
enum PayoutStatus: string
{
    case Pending = 'pending';
    case Approved = 'approved';
    case Rejected = 'rejected';
}
