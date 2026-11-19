<?php

declare(strict_types=1);

namespace Modules\DepartmentReports\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Modules\Identity\Models\User;
use Modules\Organization\Models\Department;
use Modules\Performance\Models\PerformanceCycle;
use Modules\Shared\Concerns\Auditable;

/**
 * The monthly department report (M7): sections compiled from system data (snapshot in `data`), the manager's notes,
 * refreshed until the manager submits it to Administration.
 *
 * @property string $id
 * @property string $cycle_id
 * @property string $department_id
 * @property array<string, mixed>|null $data
 * @property Carbon|null $compiled_at
 * @property string|null $manager_notes
 * @property string $status draft | submitted
 * @property string|null $submitted_by_user_id
 * @property Carbon|null $submitted_at
 * @property-read PerformanceCycle $cycle
 * @property-read Department $department
 */
#[Fillable(['cycle_id', 'department_id', 'data', 'compiled_at', 'manager_notes', 'status', 'submitted_by_user_id', 'submitted_at'])]
final class DepartmentReport extends Model
{
    use Auditable;
    use HasUuids;

    public const string DRAFT = 'draft';

    public const string SUBMITTED = 'submitted';

    public function isSubmitted(): bool
    {
        return $this->status === self::SUBMITTED;
    }

    /** @return BelongsTo<PerformanceCycle, $this> */
    public function cycle(): BelongsTo
    {
        return $this->belongsTo(PerformanceCycle::class, 'cycle_id');
    }

    /** @return BelongsTo<Department, $this> */
    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }

    /** @return BelongsTo<User, $this> */
    public function submittedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'submitted_by_user_id');
    }

    /** @return list<string> */
    public function auditExcluded(): array
    {
        // The compiled data is large and derived; changes of notes / status are what matter.
        return ['data', 'compiled_at'];
    }

    protected function casts(): array
    {
        return [
            'data' => 'array',
            'compiled_at' => 'datetime',
            'submitted_at' => 'datetime',
        ];
    }
}
