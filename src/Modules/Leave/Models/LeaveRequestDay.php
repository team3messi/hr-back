<?php

declare(strict_types=1);

namespace Modules\Leave\Models;

use Database\Factories\LeaveRequestDayFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Modules\Leave\Enums\DayPart;

/**
 * One counted day (or the minutes of an hourly leave) of a request. Active rows reserve or consume
 * balance; withdrawn, rejected, cancelled or shortened-away rows are deactivated (is_active = false).
 *
 * @property string $id
 * @property string $leave_request_id
 * @property string $employee_id
 * @property string $leave_type_id
 * @property Carbon $date
 * @property int $year
 * @property int $month
 * @property DayPart $part
 * @property float $amount
 * @property bool $is_active
 * @property-read LeaveRequest $request
 */
#[Fillable(['leave_request_id', 'employee_id', 'leave_type_id', 'date', 'year', 'month', 'part', 'amount', 'is_active'])]
#[UseFactory(LeaveRequestDayFactory::class)] final class LeaveRequestDay extends Model
{
    /** @use HasFactory<LeaveRequestDayFactory> */
    use HasFactory;

    use HasUuids;

    /** @return BelongsTo<LeaveRequest, $this> */
    public function request(): BelongsTo
    {
        return $this->belongsTo(LeaveRequest::class, 'leave_request_id');
    }

    /** @return BelongsTo<LeaveType, $this> */
    public function leaveType(): BelongsTo
    {
        return $this->belongsTo(LeaveType::class);
    }

    protected function casts(): array
    {
        return [
            'date' => 'date',
            'year' => 'integer',
            'month' => 'integer',
            'part' => DayPart::class,
            'amount' => 'float',
            'is_active' => 'boolean',
        ];
    }
}
