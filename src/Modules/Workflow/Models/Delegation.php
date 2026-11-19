<?php

declare(strict_types=1);

namespace Modules\Workflow\Models;

use Carbon\CarbonInterface;
use Database\Factories\DelegationFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Modules\Employees\Models\Employee;
use Modules\Identity\Models\User;

/**
 * A manager (delegator) lets one employee (delegate) decide their approval steps for a date range (R18).
 * The delegate acts "on behalf of" the manager; the manager can still act. Audited as delegation_created /
 * delegation_revoked.
 *
 * @property string $id
 * @property string $delegator_employee_id
 * @property string $delegate_employee_id
 * @property Carbon $starts_on
 * @property Carbon $ends_on
 * @property string|null $reason
 * @property string|null $created_by_user_id
 * @property Carbon|null $revoked_at
 * @property string|null $revoked_by_user_id
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Employee $delegator
 * @property-read Employee $delegate
 * @property-read User|null $createdBy
 * @property-read User|null $revokedBy
 */
#[Fillable(['delegator_employee_id', 'delegate_employee_id', 'starts_on', 'ends_on', 'reason', 'created_by_user_id', 'revoked_at', 'revoked_by_user_id'])]
#[UseFactory(DelegationFactory::class)]
final class Delegation extends Model
{
    /** @use HasFactory<DelegationFactory> */
    use HasFactory;

    use HasUuids;

    /** @return BelongsTo<Employee, $this> */
    public function delegator(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'delegator_employee_id');
    }

    /** @return BelongsTo<Employee, $this> */
    public function delegate(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'delegate_employee_id');
    }

    /** @return BelongsTo<User, $this> */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    /** @return BelongsTo<User, $this> */
    public function revokedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'revoked_by_user_id');
    }

    /**
     * Not revoked and covering the date.
     *
     * @param  Builder<self>  $query
     */
    public function scopeActiveOn(Builder $query, CarbonInterface $date): void
    {
        $day = $date->toDateString();

        $query->whereNull('revoked_at')->whereDate('starts_on', '<=', $day)->whereDate('ends_on', '>=', $day);
    }

    public function isActiveOn(CarbonInterface $date): bool
    {
        return $this->revoked_at === null
            && $this->starts_on->toDateString() <= $date->toDateString()
            && $this->ends_on->toDateString() >= $date->toDateString();
    }

    protected function casts(): array
    {
        return [
            'starts_on' => 'date',
            'ends_on' => 'date',
            'revoked_at' => 'datetime',
        ];
    }
}
