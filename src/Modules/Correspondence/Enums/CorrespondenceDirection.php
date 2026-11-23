<?php

declare(strict_types=1);

namespace Modules\Correspondence\Enums;

enum CorrespondenceDirection: string
{
    case Incoming = 'incoming';
    case Outgoing = 'outgoing';

    /** The number prefix (Q-CO1): IN-YYYY-NNNN / OUT-YYYY-NNNN. */
    public function prefix(): string
    {
        return $this === self::Incoming ? 'IN' : 'OUT';
    }
}
