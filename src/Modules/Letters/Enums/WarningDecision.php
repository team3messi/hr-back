<?php

declare(strict_types=1);

namespace Modules\Letters\Enums;

enum WarningDecision: string
{
    case Approved = 'approved';
    case Rejected = 'rejected';
}
