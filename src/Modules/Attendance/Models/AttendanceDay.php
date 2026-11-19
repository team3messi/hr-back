<?php

declare(strict_types=1);

namespace Modules\Attendance\Models;

use Database\Factories\AttendanceDayFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Modules\Attendance\Enums\DayStatus;
use Modules\Employees\Models\Employee;

/**
 * The computed attendance of one employee on one date (T9). Always rebuilt by the calculator, never edited by hand.
 *
 * @property string $id
 * @property string $employee_id
 * @property Carbon $date
 * @property DayStatus $status
 * @property bool $is_excused
 * @property Carbon|null $scheduled_start
 * @property Carbon|null $scheduled_end
 * @property Carbon|null $first_in
 * @property Carbon|null $last_out
 * @property int|null $worked_minutes
 * @property int $late_minutes
 * @property int $early_leave_minutes
 * @property int $overtime_minutes
 * @property int $covered_by_leave_minutes
 * @property string|null $work_schedule_id
 * @property Carbon $computed_at
 * @property Carbon|null $absence_notified_at
 * @property Carbon|null $incomplete_notified_at
 */
#[Fillable([
    'employee_id', 'date', 'status', 'is_excused', 'scheduled_start', 'scheduled_end', 'first_in', 'last_out',
    'worked_minutes', 'late_minutes', 'early_leave_minutes', 'overtime_minutes', 'covered_by_leave_minutes',
    'work_schedule_id', 'computed_at', 'absence_notified_at', 'incomplete_notified_at',
])]
#[UseFactory(AttendanceDayFactory::class)]
final class AttendanceDay extends Model
{
    /** @use HasFactory<AttendanceDayFactory> */
    use HasFactory;

    use HasUuids;

    /** @return BelongsTo<Employee, $this> */
    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    protected function casts(): array
    {
        return [
            'date' => 'date',
            'status' => DayStatus::class,
            'is_excused' => 'boolean',
            'scheduled_start' => 'datetime',
            'scheduled_end' => 'datetime',
            'first_in' => 'datetime',
            'last_out' => 'datetime',
            'worked_minutes' => 'integer',
            'late_minutes' => 'integer',
            'early_leave_minutes' => 'integer',
            'overtime_minutes' => 'integer',
            'covered_by_leave_minutes' => 'integer',
            'computed_at' => 'datetime',
            'absence_notified_at' => 'datetime',
            'incomplete_notified_at' => 'datetime',
        ];
    }
}
