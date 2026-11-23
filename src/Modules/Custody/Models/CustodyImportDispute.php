<?php

declare(strict_types=1);

namespace Modules\Custody\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Modules\Custody\Enums\ImportDisputeStatus;
use Modules\Employees\Models\Employee;
use Modules\Identity\Models\User;
use Modules\Organization\Models\Department;
use Modules\Store\Models\StoreImport;

/**
 * A recipient's dispute of custody imported in their name (STORE_IMPORT_PLAN D3 / D4): one per import summary
 * (import + holder), covering chosen lines with a reason; decided by HR (reject / uphold).
 *
 * @property string $id
 * @property string $store_import_id
 * @property string $submitted_by_user_id
 * @property string|null $employee_id the holder (personal custody)
 * @property string|null $department_id the holder (department custody)
 * @property string $reason
 * @property ImportDisputeStatus $status
 * @property string|null $decided_by_user_id
 * @property Carbon|null $decided_at
 * @property string|null $decision_note
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read StoreImport|null $storeImport
 * @property-read User $submittedBy
 * @property-read User|null $decidedBy
 * @property-read Employee|null $employee
 * @property-read Department|null $department
 * @property-read Collection<int, CustodyImportDisputeLine> $lines
 */
#[Fillable(['store_import_id', 'submitted_by_user_id', 'employee_id', 'department_id', 'reason', 'status', 'decided_by_user_id', 'decided_at', 'decision_note'])]
final class CustodyImportDispute extends Model
{
    use HasUuids;

    /** @return BelongsTo<StoreImport, $this> */
    public function storeImport(): BelongsTo
    {
        return $this->belongsTo(StoreImport::class, 'store_import_id');
    }

    /** @return BelongsTo<User, $this> */
    public function submittedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'submitted_by_user_id');
    }

    /** @return BelongsTo<User, $this> */
    public function decidedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by_user_id');
    }

    /** @return BelongsTo<Employee, $this> */
    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'employee_id')->withTrashed();
    }

    /** @return BelongsTo<Department, $this> */
    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class, 'department_id');
    }

    /** @return HasMany<CustodyImportDisputeLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(CustodyImportDisputeLine::class, 'dispute_id')->orderBy('id');
    }

    public function isPending(): bool
    {
        return $this->status === ImportDisputeStatus::Pending;
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'status' => ImportDisputeStatus::class,
            'decided_at' => 'datetime',
        ];
    }
}
