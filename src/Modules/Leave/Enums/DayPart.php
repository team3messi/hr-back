<?php

declare(strict_types=1);

namespace Modules\Leave\Enums;

enum DayPart: string
{
    /** A whole day (half days are not offered: only full days and hourly leave). */
    case Full = 'full';
    case Hours = 'hours';
}
