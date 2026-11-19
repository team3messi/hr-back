<?php

declare(strict_types=1);

namespace Modules\Requests\Models;

use Database\Factories\FaultReportFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Support\Carbon;
use Modules\Employees\Models\Employee;
use Modules\Identity\Enums\Permission;
use Modules\Identity\Models\User;
use Modules\Organization\Models\Department;
use Modules\Requests\Contracts\HasAttachments;
use Modules\Requests\Enums\FaultStatus;
use Modules\Shared\Concerns\Auditable;

/**
 * A fault / damage report (D10, E11). No approval chain: it goes straight to Administration, which moves it
 * open → in_progress → resolved | closed_not_fault. Visible to the reporter, the CURRENT manager(s) of the
 * department recorded at report time (whole subtree) and fault_reports.manage.
 *
 * @property string $id
 * @property string $reporter_employee_id
 * @property string|null $reported_by_user_id
 * @property string $department_id reporter's department at report time
 * @property string|null $custody_record_id the reporter's (or their department's) custody item at fault (K10)
 * @property string $item_text
 * @property string|null $location
 * @property string $description
 * @property FaultStatus $status
 * @property string|null $status_note
 * @property string|null $handled_by_user_id
 * @property Carbon|null $resolved_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Employee $reporter
 * @property-read Department $department
 * @property-read User|null $handledBy
 * @property-read Collection<int, RequestAttachment> $attachments
 * @property-read Collection<int, FaultReportStatusChange> $statusChanges
 */
#[Fillable(['reporter_employee_id', 'reported_by_user_id', 'department_id', 'custody_record_id', 'item_text', 'location', 'description', 'status', 'status_note', 'handled_by_user_id', 'resolved_at'])]
#[UseFactory(FaultReportFactory::class)]
final class FaultReport extends Model implements HasAttachments
{
    use Auditable;

    /** @use HasFactory<FaultReportFactory> */
    use HasFactory;

    use HasUuids;

    /** @return BelongsTo<Employee, $this> */
    public function reporter(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'reporter_employee_id')->withTrashed();
    }

    /** @return BelongsTo<Department, $this> */
    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }

    /** @return BelongsTo<User, $this> */
    public function handledBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'handled_by_user_id');
    }

    /** @return HasMany<FaultReportStatusChange, $this> Oldest first. */
    public function statusChanges(): HasMany
    {
        return $this->hasMany(FaultReportStatusChange::class)->orderBy('occurred_at')->orderBy('id');
    }

    /** @return MorphMany<RequestAttachment, $this> */
    public function attachments(): MorphMany
    {
        return $this->morphMany(RequestAttachment::class, 'attachable');
    }

    public function attachmentOwner(): Employee
    {
        return $this->reporter;
    }

    /**
     * The reporter, fault_reports.manage, or a current manager of the recorded department or of any ancestor
     * of it (subtree rights).
     */
    public function attachmentsVisibleTo(User $user): bool
    {
        return $this->isVisibleTo($user);
    }

    public function isVisibleTo(User $user): bool
    {
        if ($user->employee_id === $this->reporter_employee_id || $user->can(Permission::FaultReportsManage->value)) {
            return true;
        }

        return $user->employee !== null
            && in_array($this->department_id, $user->employee->managedDepartmentSubtreeIds(), true);
    }

    protected function casts(): array
    {
        return [
            'status' => FaultStatus::class,
            'resolved_at' => 'datetime',
        ];
    }
}
