<?php

declare(strict_types=1);

namespace Modules\Custody\Enums;

use Carbon\CarbonImmutable;

/** How often Administration wants shared custody counted (K7). */
enum CountFrequency: string
{
    case Monthly = 'monthly';
    case Quarterly = 'quarterly';
    case Semiannual = 'semiannual';
    case Annual = 'annual';

    public function next(CarbonImmutable $from): CarbonImmutable
    {
        return $from->addMonthsNoOverflow(match ($this) {
            self::Monthly => 1,
            self::Quarterly => 3,
            self::Semiannual => 6,
            self::Annual => 12,
        });
    }
}
