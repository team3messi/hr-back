<?php

declare(strict_types=1);

namespace Modules\Custody\Enums;

enum CountStatus: string
{
    case Open = 'open';
    /** V38: submitted = final; there is no review step (old submitted / reviewed counts were migrated to it). */
    case Completed = 'completed';
}
