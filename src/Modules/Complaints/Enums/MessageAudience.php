<?php

declare(strict_types=1);

namespace Modules\Complaints\Enums;

enum MessageAudience: string
{
    /** Seen by the complainant and the handlers. */
    case Shared = 'shared';

    /** Handlers only. */
    case Internal = 'internal';
}
