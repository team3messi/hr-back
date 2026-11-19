<?php

declare(strict_types=1);

namespace Modules\Attendance\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * T3: records that the monthly lateness warning was sent (once per employee per month).
 *
 * @property string $id
 * @property string $employee_id
 * @property int $year
 * @property int $month
 * @property int $minutes_at_warning
 * @property Carbon $sent_at
 */
#[Fillable(['employee_id', 'year', 'month', 'minutes_at_warning', 'sent_at'])]
final class AttendanceLatenessWarning extends Model
{
    use HasUuids;

    protected function casts(): array
    {
        return [
            'year' => 'integer',
            'month' => 'integer',
            'minutes_at_warning' => 'integer',
            'sent_at' => 'datetime',
        ];
    }
}
