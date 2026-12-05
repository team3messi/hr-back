<?php

declare(strict_types=1);

namespace Modules\Performance\Enums;

/** What an evaluation form covers (V55). Only MONTHLY forms count in summaries, indicators and monthly monitoring. */
enum PeriodType: string
{
    case Monthly = 'monthly';
    case Weekly = 'weekly';
    case Custom = 'custom';
}
