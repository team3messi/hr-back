<?php

declare(strict_types=1);

namespace Modules\Store\Enums;

enum RecipientType: string
{
    case Employee = 'employee';
    case Department = 'department';
}
