<?php

declare(strict_types=1);

namespace Modules\Store\Enums;

/** R4: a store handover moves stock; a registration records what is already in a room, without stock. */
enum HandoverKind: string
{
    case Store = 'store';
    case Registration = 'registration';
}
