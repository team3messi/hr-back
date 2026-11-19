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
 */
#[Fillable([
    'employee_id', 'fingerprint_id', 'punched_at', 'source', 'device_id', 'import_batch_id', 'fingerprint_correction_id',
    'raw', 'reason', 'created_by_user_id', 'voided_at', 'voided_by_user_id', 'void_reason',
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
        $query->whereNull('voided_at');
    }

    /** @param  Builder<self>  $query */
    public function scopeUnmatched(Builder $query): void
    {
        $query->whereNull('employee_id')->whereNull('voided_at');
    }

    /** @return list<string> */
    public function auditExcluded(): array
    {
        return ['raw'];
    }

    protected function casts(): array
    {
        return [
            'punched_at' => 'datetime',
            'source' => PunchSource::class,
            'raw' => 'array',
            'voided_at' => 'datetime',
        ];
    }
}
