<?php

declare(strict_types=1);

namespace Modules\Store\Enums;

enum StoreUnitStatus: string
{
    case InStock = 'in_stock';
    case InCustody = 'in_custody';
    case WrittenOff = 'written_off';
}
