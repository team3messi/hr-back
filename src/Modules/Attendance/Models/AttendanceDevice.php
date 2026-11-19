<?php

declare(strict_types=1);

namespace Modules\Attendance\Models;

use Database\Factories\AttendanceDeviceFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Attributes\UsePolicy;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Modules\Attendance\Policies\AttendanceDevicePolicy;
use Modules\Shared\Concerns\Auditable;

/**
 * A registered ZKTeco device (T1/T8). Pushes are accepted only from active devices with a known serial number,
 * and only from allowed IPs when `allowed_ips` is set.
 *
 * @property string $id
 * @property string $serial_number
 * @property string $name
 * @property string|null $location
 * @property list<string>|null $allowed_ips
 * @property bool $is_active
 * @property Carbon|null $last_seen_at
 */
#[Fillable(['serial_number', 'name', 'location', 'allowed_ips', 'is_active', 'last_seen_at'])]
#[UseFactory(AttendanceDeviceFactory::class)]
#[UsePolicy(AttendanceDevicePolicy::class)]
final class AttendanceDevice extends Model
{
    use Auditable;

    /** @use HasFactory<AttendanceDeviceFactory> */
    use HasFactory;

    use HasUuids;

    /** @return HasMany<AttendancePunch, $this> */
    public function punches(): HasMany
    {
        return $this->hasMany(AttendancePunch::class, 'device_id');
    }

    /** @return list<string> */
    public function auditExcluded(): array
    {
        return ['last_seen_at'];
    }

    protected function casts(): array
    {
        return [
            'allowed_ips' => 'array',
            'is_active' => 'boolean',
            'last_seen_at' => 'datetime',
        ];
    }
}
