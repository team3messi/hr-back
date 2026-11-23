<?php

declare(strict_types=1);

namespace Modules\Store\Enums;

/** Which workbook an import reads: the store workbook (STORE_IMPORT_PLAN) or the room inventory forms (ROOMS_PLAN R10). */
enum StoreImportTemplate: string
{
    case Store = 'store';
    case Rooms = 'rooms';
}
