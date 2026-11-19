<?php

declare(strict_types=1);

namespace Modules\Store\Enums;

/** K4: the fixed unit list (extend by adding cases). */
enum StoreUnit: string
{
    case Piece = 'piece';
    case Box = 'box';
    case Pack = 'pack';
    case Ream = 'ream';
    case Set = 'set';
    case Kg = 'kg';
    case Litre = 'litre';
    case Metre = 'metre';

    /** Weights, volumes and lengths may be fractional (up to 3 decimals); counted units are whole numbers. */
    public function allowsFractions(): bool
    {
        return in_array($this, [self::Kg, self::Litre, self::Metre], true);
    }
}
