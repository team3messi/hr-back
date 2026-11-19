<?php

declare(strict_types=1);

namespace Modules\Custody\Enums;

enum CountStatus: string
{
    case Open = 'open';
    case Submitted = 'submitted';
    case Reviewed = 'reviewed';
}
