<?php

declare(strict_types=1);

namespace Modules\Custody\Enums;

/** K3: good → back to stock; damaged → not to stock, Administration decides. (Lost = a write-off, not a return.) */
enum ReturnCondition: string
{
    case Good = 'good';
    case Damaged = 'damaged';
}
