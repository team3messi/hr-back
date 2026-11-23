<?php

declare(strict_types=1);

namespace Modules\Store\Enums;

/** The life of a store-workbook import (docs/STORE_IMPORT_PLAN.md §3). */
enum StoreImportStatus: string
{
    case Processing = 'processing';
    case PreviewReady = 'preview_ready';
    case Applied = 'applied';
    case Failed = 'failed';
    case Expired = 'expired';
}
