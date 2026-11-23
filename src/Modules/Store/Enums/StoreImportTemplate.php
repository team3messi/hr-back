<?php

declare(strict_types=1);

namespace Modules\Store\Enums;

/** Which workbook an import reads: the store workbook (SI-D1–SI-D9) or the room inventory forms (RM-R10). */
enum StoreImportTemplate: string
{
    case Store = 'store';
    case Rooms = 'rooms';
}
