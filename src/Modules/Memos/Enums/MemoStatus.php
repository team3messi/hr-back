<?php

declare(strict_types=1);

namespace Modules\Memos\Enums;

enum MemoStatus: string
{
    case Pending = 'pending';
    case Converted = 'converted';
    case Rejected = 'rejected';
    case Cancelled = 'cancelled';
}
