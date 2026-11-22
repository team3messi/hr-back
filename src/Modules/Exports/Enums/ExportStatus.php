<?php

declare(strict_types=1);

namespace Modules\Exports\Enums;

enum ExportStatus: string
{
    case Queued = 'queued';
    case Running = 'running';
    case Done = 'done';
    case Failed = 'failed';
    case Expired = 'expired';
}
