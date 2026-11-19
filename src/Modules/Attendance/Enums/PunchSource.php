<?php

declare(strict_types=1);

namespace Modules\Attendance\Enums;

enum PunchSource: string
{
    case Device = 'device';
    case Import = 'import';
    case Manual = 'manual';         // HR direct punch (T5)
    case Correction = 'correction'; // approved fingerprint correction (T7)
}
