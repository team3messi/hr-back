<?php

declare(strict_types=1);

namespace Modules\Custody\Models;

use Database\Factories\InventoryCountFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Modules\Custody\Enums\CountStatus;
use Modules\Employees\Models\Employee;
use Modules\Identity\Models\User;
use Modules\Organization\Models\Department;
use Modules\Shared\Concerns\Auditable;

/**
 * One count session of a department's shared custody (K7): opened by the schedule job (or ad hoc), counted by the
 * follow-up person (or the manager) within 3 working days. V38: submitting completes it (final; no review).
 *
 * @property string $id
 * @property string|null $schedule_id
 * @property string $department_id
 * @property Carbon $due_on
 * @property CountStatus $status
 * @property string|null $counted_by_employee_id
 * @property Carbon|null $submitted_at
 * @property string|null $reviewed_by_user_id history only: counts reviewed before V38
 * @property Carbon|null $reviewed_at
 * @property string|null $notes
 * @property string|null $room_id R7: a room count (one per room); null = the department's room-less shared custody
 * @property string|null $signed_by_employee_id R6: the room's responsible who signed (the submit with password)
 * @property Carbon|null $signed_at
 * @property bool $has_differences V38: a counted quantity or condition differs from the records (set at submit)
 * @property Carbon|null $created_at
 * @property-read Department $department
 * @property-read Room|null $room
 * @property-read Employee|null $signedBy
 * @property-read Collection<int, InventoryCountLine> $lines
 */
#[Fillable(['schedule_id', 'department_id', 'due_on', 'status', 'counted_by_employee_id', 'submitted_at', 'reviewed_by_user_id', 'reviewed_at', 'notes', 'room_id', 'signed_by_employee_id', 'signed_at', 'has_differences'])]
#[UseFactory(InventoryCountFactory::class)]
final class InventoryCount extends Model
{
    use Auditable;

    /** @use HasFactory<InventoryCountFactory> */
    use HasFactory;

    use HasUuids;

    /** @return BelongsTo<Department, $this> */
    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }

    /** @return BelongsTo<Room, $this> */
    public function room(): BelongsTo
    {
        return $this->belongsTo(Room::class);
    }

    /** @return BelongsTo<Employee, $this> */
    public function signedBy(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'signed_by_employee_id')->withTrashed();
    }

    /** @return BelongsTo<Employee, $this> */
    public function countedBy(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'counted_by_employee_id')->withTrashed();
    }

    /** @return BelongsTo<User, $this> */
    public function reviewedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by_user_id');
    }

    /** @return HasMany<InventoryCountFile, $this> */
    public function files(): HasMany
    {
        return $this->hasMany(InventoryCountFile::class)->orderBy('created_at')->orderBy('id');
    }

    /** @return HasMany<InventoryCountLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(InventoryCountLine::class)->orderBy('created_at')->orderBy('id');
    }

    protected function casts(): array
    {
        return [
            'due_on' => 'date',
            'status' => CountStatus::class,
            'has_differences' => 'boolean',
            'submitted_at' => 'datetime',
            'reviewed_at' => 'datetime',
            'signed_at' => 'datetime',
        ];
    }
}
