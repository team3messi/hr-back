<?php

declare(strict_types=1);

namespace Modules\HrImports\Enums;

enum HrImportStatus: string
{
    case Processing = 'processing';
    case PreviewReady = 'preview_ready';
    case Applied = 'applied';
    case Failed = 'failed';
    case Expired = 'expired';
}
