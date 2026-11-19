<?php

declare(strict_types=1);

namespace Modules\Leave\Enums;

enum DayPart: string
{
    case Full = 'full';
    case FirstHalf = 'first_half';
    case SecondHalf = 'second_half';
    case Hours = 'hours';
}
