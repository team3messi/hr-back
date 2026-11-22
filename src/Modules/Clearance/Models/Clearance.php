<?php

declare(strict_types=1);

namespace Modules\Clearance\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Modules\Clearance\Enums\ClearanceItemStatus;
use Modules\Clearance\Enums\ClearanceStatus;
use Modules\Employees\Models\Employee;

/**
 * The custody clearance (براءة ذمة) opened by one termination of an employee (Phase 11 §3). Never deleted.
 *
 * @property string $id
 * @property string $employee_id
 * @property Carbon $terminated_at
 * @property ClearanceStatus $status
 * @property Carbon $opened_at
 * @property Carbon|null $completed_at
 * @property string|null $completed_by_user_id
 * @property Carbon|null $last_reminded_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Employee $employee
 * @property-read Collection<int, ClearanceItem> $items
 * @property-read Collection<int, ClearanceCertificate> $certificates
 */
#[Fillable(['employee_id', 'terminated_at', 'status', 'opened_at', 'completed_at', 'completed_by_user_id', 'last_reminded_at'])]
final class Clearance extends Model
{
    use HasUuids;

    /** @return BelongsTo<Employee, $this> */
    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class)->withTrashed();
    }

    /** @return HasMany<ClearanceItem, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(ClearanceItem::class)->orderBy('created_at')->orderBy('id');
    }

    /** @return HasMany<ClearanceCertificate, $this> */
    public function certificates(): HasMany
    {
        return $this->hasMany(ClearanceCertificate::class)->orderBy('issued_at')->orderBy('id');
    }

    public function hasPendingItems(): bool
    {
        return $this->items()->where('status', ClearanceItemStatus::Pending)->exists();
    }

    protected function casts(): array
    {
        return [
            'terminated_at' => 'date',
            'status' => ClearanceStatus::class,
            'opened_at' => 'datetime',
            'completed_at' => 'datetime',
            'last_reminded_at' => 'datetime',
        ];
    }
}
