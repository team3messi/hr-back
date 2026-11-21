<?php

declare(strict_types=1);

namespace Modules\Identity\Enums;

enum PasswordResetRequestStatus: string
{
    case Pending = 'pending';
    case Approved = 'approved';
    case Rejected = 'rejected';
    case Cancelled = 'cancelled';
}
