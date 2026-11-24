<?php

declare(strict_types=1);

namespace Modules\Memos\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Modules\Employees\Models\Employee;
use Modules\Identity\Enums\Permission;
use Modules\Identity\Models\User;
use Modules\Memos\Enums\IssueStatus;
use Modules\Shared\Concerns\Auditable;

/**
 * A tracked issue (§7, decision #18), created from an approved PROBLEM memo; handled by Administration
 * (issues.manage). The reporter and their current managers follow it.
 *
 * @property string $id
 * @property string $number IS-YYYY-NNNN
 * @property string $reporter_employee_id
 * @property string|null $memo_id
 * @property string $title
 * @property string $description
 * @property IssueStatus $status
 * @property string|null $status_note
 * @property string|null $handled_by_user_id
 * @property Carbon|null $resolved_at
 * @property Carbon|null $created_at
 * @property-read Employee $reporter
 * @property-read Collection<int, IssueStatusChange> $statusChanges
 */
#[Fillable(['number', 'reporter_employee_id', 'memo_id', 'title', 'description', 'status', 'status_note', 'handled_by_user_id', 'resolved_at'])]
final class Issue extends Model
{
    use Auditable;
    use HasUuids;

    /** @return BelongsTo<Employee, $this> */
    public function reporter(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'reporter_employee_id')->withTrashed();
    }

    /** @return HasMany<IssueStatusChange, $this> */
    public function statusChanges(): HasMany
    {
        return $this->hasMany(IssueStatusChange::class)->orderBy('created_at')->orderBy('id');
    }

    public function isVisibleTo(User $user): bool
    {
        return $user->employee_id === $this->reporter_employee_id
            || $user->can(Permission::IssuesManage->value)
            || $user->can(Permission::MemosViewAll->value)
            || ($user->employee?->isManagerOf($this->reporter) ?? false);
    }

    /** @return BelongsTo<User, $this> */
    public function handledBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'handled_by_user_id');
    }

    protected function casts(): array
    {
        return ['status' => IssueStatus::class, 'resolved_at' => 'datetime'];
    }
}
