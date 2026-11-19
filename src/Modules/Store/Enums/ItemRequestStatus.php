<?php

declare(strict_types=1);

namespace Modules\Store\Enums;

enum ItemRequestStatus: string
{
    case Pending = 'pending';
    case Approved = 'approved';
    case Rejected = 'rejected';
    case Cancelled = 'cancelled';
    case PartiallyHandedOver = 'partially_handed_over';
    case HandedOver = 'handed_over';
    case Closed = 'closed';
}
