<?php

declare(strict_types=1);

namespace Modules\Letters\Enums;

enum ThankYouStatus: string
{
    case Draft = 'draft';
    case Issued = 'issued';     // approved by the CEO: numbered, archived, the employee notified (G3)
    case Cancelled = 'cancelled';
}
