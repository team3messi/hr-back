<?php

declare(strict_types=1);

namespace Modules\Custody\Enums;

/** A dispute of imported custody (SI-D4). */
enum ImportDisputeStatus: string
{
    case Pending = 'pending';
    case Rejected = 'rejected';
    case Upheld = 'upheld';
}
