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
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Modules\Attendance\Policies\AttendanceDevicePolicy;
use Modules\Identity\Models\User;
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
 * @property string|null $registered_by_user_id G-45
 * @property string|null $allowed_ips_changed_by_user_id G-45: the last allow-list change
 * @property string $approval_status G-46: pending | approved (a new device or any allow-list change needs a second person)
 * @property string|null $approved_by_user_id
 * @property Carbon|null $approved_at
 */
#[Fillable(['serial_number', 'name', 'location', 'allowed_ips', 'is_active', 'last_seen_at', 'registered_by_user_id', 'allowed_ips_changed_by_user_id', 'approval_status', 'approved_by_user_id', 'approved_at'])]
#[UseFactory(AttendanceDeviceFactory::class)]
#[UsePolicy(AttendanceDevicePolicy::class)]
final class AttendanceDevice extends Model
{
    use Auditable;

    /** @use HasFactory<AttendanceDeviceFactory> */
    use HasFactory;

    use HasUuids;

    public const string PENDING = 'pending';

    public const string APPROVED = 'approved';

    public function isApproved(): bool
    {
        return $this->approval_status === self::APPROVED;
    }

    /** G-46: the person who registered it or made its last allowed-IP change (never releases / approves its punches). */
    public function isSetUpBy(User $user): bool
    {
        return in_array($user->id, array_filter([$this->registered_by_user_id, $this->allowed_ips_changed_by_user_id]), true);
    }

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

    /** @return BelongsTo<User, $this> */
    public function approvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by_user_id');
    }

    /** @return BelongsTo<User, $this> */
    public function registeredBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'registered_by_user_id');
    }

    /** @return BelongsTo<User, $this> */
    public function allowedIpsChangedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'allowed_ips_changed_by_user_id');
    }

    protected function casts(): array
    {
        return [
            'allowed_ips' => 'array',
            'is_active' => 'boolean',
            'last_seen_at' => 'datetime',
            'approved_at' => 'datetime',
        ];
    }
}
