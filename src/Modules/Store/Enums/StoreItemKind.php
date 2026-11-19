<?php

declare(strict_types=1);

namespace Modules\Store\Enums;

enum StoreItemKind: string
{
    case Consumable = 'consumable';
    case Returnable = 'returnable';
}
