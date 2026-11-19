<?php

declare(strict_types=1);

namespace Modules\Leave\Enums;

enum LeaveCounting: string
{
    /** Company working days (or the employee's scheduled days for part-time, E3). */
    case WorkingDays = 'working_days';

    /** Every calendar day (maternity). */
    case CalendarDays = 'calendar_days';
}
