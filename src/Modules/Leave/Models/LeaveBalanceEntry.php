<?php

declare(strict_types=1);

namespace Modules\Leave\Models;

use Database\Factories\LeaveBalanceEntryFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use LogicException;
use Modules\Employees\Models\Employee;
use Modules\Identity\Models\User;
use Modules\Leave\Enums\LedgerKind;

/**
 * Append-only balance ledger entry (credits and manual moves; consumption lives in leave_request_days).
 * Rows are never updated or deleted: a database trigger rejects it, and so does the model.
 *
 * @property string $id
 * @property string $employee_id
 * @property string $leave_type_id
 * @property int $year
 * @property int|null $month
 * @property LedgerKind $kind
 * @property float $amount
 * @property Carbon $effective_on
 * @property string|null $reason
 * @property string|null $leave_request_id
 * @property string|null $created_by_user_id
 * @property Carbon|null $created_at
 * @property-read LeaveType $leaveType
 */
#[Fillable(['employee_id', 'leave_type_id', 'year', 'month', 'kind', 'amount', 'effective_on', 'reason', 'leave_request_id', 'created_by_user_id'])]
#[UseFactory(LeaveBalanceEntryFactory::class)] final class LeaveBalanceEntry extends Model
{
    /** @use HasFactory<LeaveBalanceEntryFactory> */
    use HasFactory;

    use HasUuids;

    protected static function booted(): void
    {
        self::updating(fn (): never => throw new LogicException('leave_balance_entries is append-only.'));
        self::deleting(fn (): never => throw new LogicException('leave_balance_entries is append-only.'));
    }

    /** @return BelongsTo<Employee, $this> */
    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    /** @return BelongsTo<LeaveType, $this> */
    public function leaveType(): BelongsTo
    {
        return $this->belongsTo(LeaveType::class);
    }

    /** @return BelongsTo<User, $this> */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    protected function casts(): array
    {
        return [
            'year' => 'integer',
            'month' => 'integer',
            'kind' => LedgerKind::class,
            'amount' => 'float',
            'effective_on' => 'date',
        ];
    }
}
