<?php

declare(strict_types=1);

namespace Modules\Custody\Enums;

enum CustodyStatus: string
{
    case Open = 'open';
    case Returned = 'returned';
    case WrittenOff = 'written_off';
    case Transferred = 'transferred';
}
