<?php

declare(strict_types=1);

namespace Modules\Requests\Enums;

/**
 * Administrative need status (D10, D11): pending while in its approval chain (Employee → manager →
 * Administration), then completed (Administration's final approval), rejected or cancelled (withdrawn).
 */
enum AdministrativeNeedStatus: string
{
    case Pending = 'pending';
    case Rejected = 'rejected';
    case Cancelled = 'cancelled';
    case Completed = 'completed';

    /** Lang key of the status label. */
    public function labelKey(): string
    {
        return 'requests.need_status.'.$this->value;
    }
}
