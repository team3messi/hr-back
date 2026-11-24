<?php

declare(strict_types=1);

namespace Modules\Attendance\Models;

use Database\Factories\AttendancePunchFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Modules\Attendance\Enums\PunchSource;
use Modules\Employees\Models\Employee;
use Modules\Identity\Models\User;
use Modules\Shared\Concerns\Auditable;

/**
 * One punch from any source. Never deleted: HR voids it instead (T5). employee_id is null while the fingerprint ID
 * isn't linked to an employee yet (unmatched, T8).
 *
 * @property string $id
 * @property string|null $employee_id
 * @property string|null $fingerprint_id
 * @property Carbon $punched_at
 * @property PunchSource $source
 * @property string|null $device_id
 * @property string|null $import_batch_id
 * @property string|null $fingerprint_correction_id
 * @property array<string, mixed>|null $raw
 * @property string|null $reason
 * @property string|null $created_by_user_id
 * @property Carbon|null $voided_at
 * @property string|null $voided_by_user_id
 * @property string|null $void_reason
 * @property Carbon|null $quarantined_at G-04: a device punch outside the accepted window, ignored until released
 * @property string|null $quarantine_reason backdated | future | own_device
 * @property Carbon|null $quarantine_released_at
 * @property string|null $quarantine_released_by_user_id
 * @property Carbon|null $quarantine_device_offline_since the device's previous contact before the push that delivered it
 * @property Carbon|null $created_at when it was delivered
 */
#[Fillable([
    'employee_id', 'fingerprint_id', 'punched_at', 'source', 'device_id', 'import_batch_id', 'fingerprint_correction_id',
    'raw', 'reason', 'created_by_user_id', 'voided_at', 'voided_by_user_id', 'void_reason',
    'quarantined_at', 'quarantine_reason', 'quarantine_released_at', 'quarantine_released_by_user_id', 'quarantine_device_offline_since',
])]
#[UseFactory(AttendancePunchFactory::class)]
final class AttendancePunch extends Model
{
    use Auditable;

    /** @use HasFactory<AttendancePunchFactory> */
    use HasFactory;

    use HasUuids;

    /** @return BelongsTo<Employee, $this> */
    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    /** @return BelongsTo<AttendanceDevice, $this> */
    public function device(): BelongsTo
    {
        return $this->belongsTo(AttendanceDevice::class, 'device_id');
    }

    /** @param  Builder<self>  $query */
    public function scopeValid(Builder $query): void
    {
        // Not voided, and not waiting in quarantine (G-04: a quarantined punch counts only once HR released it).
        $query->whereNull('voided_at')->where(fn (Builder $q) => $q->whereNull('quarantined_at')->orWhereNotNull('quarantine_released_at'));
    }

    /** @param  Builder<self>  $query */
    public function scopeUnmatched(Builder $query): void
    {
        $query->whereNull('employee_id')->valid();
    }

    /**
     * Waiting for HR's review (G-04): quarantined, neither released nor voided.
     *
     * @param  Builder<self>  $query
     */
    public function scopeInQuarantine(Builder $query): void
    {
        $query->whereNotNull('quarantined_at')->whereNull('quarantine_released_at')->whereNull('voided_at');
    }

    public function isInQuarantine(): bool
    {
        return $this->quarantined_at !== null && $this->quarantine_released_at === null && $this->voided_at === null;
    }

    /** @return list<string> */
    public function auditExcluded(): array
    {
        return ['raw'];
    }

    /** @return BelongsTo<User, $this> */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    /** @return BelongsTo<User, $this> */
    public function voidedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'voided_by_user_id');
    }

    /** @return BelongsTo<User, $this> */
    public function quarantineReleasedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'quarantine_released_by_user_id');
    }

    protected function casts(): array
    {
        return [
            'punched_at' => 'datetime',
            'source' => PunchSource::class,
            'raw' => 'array',
            'voided_at' => 'datetime',
            'quarantined_at' => 'datetime',
            'quarantine_released_at' => 'datetime',
            'quarantine_device_offline_since' => 'datetime',
        ];
    }
}
