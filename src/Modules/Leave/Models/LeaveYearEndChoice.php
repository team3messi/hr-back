<?php

declare(strict_types=1);

namespace Modules\Leave\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Modules\Employees\Models\Employee;
use Modules\Leave\Enums\PayoutStatus;
use Modules\Leave\Enums\YearEndChoice;
use Modules\Shared\Concerns\Auditable;

/**
 * V53: an employee's year-end choice for one annual leave type and year. Chosen in December of that year
 * (carry over or payout, all of the remaining days); a year closed without a choice gets a payout row with
 * `chosen_by_user_id` null. `days` is the closed year's remaining balance; payouts wait for HR (`status`).
 *
 * @property string $id
 * @property string $employee_id
 * @property string $leave_type_id
 * @property int $year
 * @property YearEndChoice $choice
 * @property string|null $chosen_by_user_id
 * @property Carbon|null $chosen_at
 * @property float|null $days
 * @property PayoutStatus|null $status
 * @property string|null $decided_by_user_id
 * @property Carbon|null $decided_at
 * @property string|null $decision_note
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Employee $employee
 * @property-read LeaveType $leaveType
 */
#[Fillable(['employee_id', 'leave_type_id', 'year', 'choice', 'chosen_by_user_id', 'chosen_at', 'days', 'status', 'decided_by_user_id', 'decided_at', 'decision_note'])]
final class LeaveYearEndChoice extends Model
{
    use Auditable;
    use HasUuids;

    /** @return BelongsTo<Employee, $this> */
    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class)->withTrashed();
    }

    /** @return BelongsTo<LeaveType, $this> */
    public function leaveType(): BelongsTo
    {
        return $this->belongsTo(LeaveType::class);
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'year' => 'integer',
            'choice' => YearEndChoice::class,
            'chosen_at' => 'datetime',
            'days' => 'float',
            'status' => PayoutStatus::class,
            'decided_at' => 'datetime',
        ];
    }
}
