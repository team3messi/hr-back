<?php

declare(strict_types=1);

namespace Modules\Store\Enums;

/** The two sheets of the store workbook, by their names in the file. */
enum StoreImportSheet: string
{
    case Items = 'items';           // رصيد المواد
    case Handovers = 'handovers';   // حركة التسليم

    public function title(): string
    {
        return match ($this) {
            self::Items => 'رصيد المواد',
            self::Handovers => 'حركة التسليم',
        };
    }
}
