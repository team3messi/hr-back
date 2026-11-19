<?php

declare(strict_types=1);

namespace Modules\Attendance\Enums;

enum DayStatus: string
{
    case Present = 'present';
    case Absent = 'absent';           // T2 (see attendance_days.is_excused)
    case Incomplete = 'incomplete';   // one punch only (T4): present, hours unknown
    case OnLeave = 'on_leave';
    case Holiday = 'holiday';
    case Weekend = 'weekend';
    case NotScheduled = 'not_scheduled';
}
