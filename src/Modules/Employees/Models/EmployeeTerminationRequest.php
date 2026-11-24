<?php

declare(strict_types=1);

namespace Modules\Employees\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Modules\Employees\Enums\TerminationRequestStatus;
use Modules\Identity\Models\User;
use Modules\Shared\Concerns\Auditable;

/**
 * V19: HR's request to terminate an employee who holds a protected role (hr, system_admin, ceo, deputy_ceo). The CEO
 * or the Deputy CEO (AccountAuthority) approves it, which runs the real termination. Audited (every step).
 *
 * @property string $id
 * @property string $employee_id
 * @property Carbon $terminated_at
 * @property string $termination_reason
 * @property string $requested_by_user_id
 * @property TerminationRequestStatus $status
 * @property string|null $decided_by_user_id
 * @property Carbon|null $decided_at
 * @property string|null $decision_note
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Employee $employee
 * @property-read User $requestedBy
 */
#[Fillable(['employee_id', 'terminated_at', 'termination_reason', 'requested_by_user_id', 'status', 'decided_by_user_id', 'decided_at', 'decision_note'])]
final class EmployeeTerminationRequest extends Model
{
    use Auditable;
    use HasUuids;

    /** @return BelongsTo<Employee, $this> */
    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class)->withTrashed();
    }

    /** @return BelongsTo<User, $this> */
    public function requestedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by_user_id');
    }

    /** @return list<string> */
    public function auditExcluded(): array
    {
        return ['termination_reason', 'decision_note'];
    }

    /** @return BelongsTo<User, $this> */
    public function decidedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by_user_id');
    }

    protected function casts(): array
    {
        return [
            'terminated_at' => 'date',
            'status' => TerminationRequestStatus::class,
            'decided_at' => 'datetime',
        ];
    }
}
