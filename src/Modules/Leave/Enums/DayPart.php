<?php

declare(strict_types=1);

namespace Modules\Leave\Enums;

enum DayPart: string
{
    /** A whole day (half days were removed by the owner: only full days and hourly leave). */
    case Full = 'full';
    case Hours = 'hours';
}
