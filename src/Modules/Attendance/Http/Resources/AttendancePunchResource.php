<?php

declare(strict_types=1);

namespace Modules\Attendance\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Attendance\Models\AttendanceDevice;
use Modules\Attendance\Models\AttendancePunch;
use Modules\Identity\Enums\Permission;
use Modules\Identity\Models\User;
use Modules\Shared\Http\Resources\LoadsSummaries;
use Modules\Shared\Services\OwnRecordGuard;
use Modules\Shared\Support\Summaries;

/**
 * A punch, voided ones included (flagged): punches are never deleted (T5). The raw device record is not exposed.
 *
 * @mixin AttendancePunch
 */
final class AttendancePunchResource extends JsonResource
{
    use LoadsSummaries;

    /** @return list<string> */
    protected static function summaryRelations(): array
    {
        return ['employee', 'createdBy.employee', 'voidedBy.employee', 'quarantineReleasedBy.employee'];
    }

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $this->loadSummaries();

        return [
            'id' => $this->id,
            /** F3 (quarantine list rows, M-2): true ⇔ POST attendance/quarantined-punches/{id}/release | void answers 2xx now. */
            'abilities' => $this->quarantineAbilities($request),
            'employee_id' => $this->employee_id,
            /** ISO 8601 (Asia/Baghdad). */
            'punched_at' => $this->punched_at->toIso8601String(),
            /** device | import | manual | correction */
            'source' => $this->source,
            /** Reason of a manual or correction punch. */
            'reason' => $this->reason,
            /** The approved fingerprint correction that added it (source = correction). */
            'fingerprint_correction_id' => $this->fingerprint_correction_id,
            'created_by_user_id' => $this->created_by_user_id,
            /** Summary (display fields only; null when you may not open it). */
            'created_by' => Summaries::user($this->resource->createdBy, self::viewerOf($request)),
            'is_voided' => $this->voided_at !== null,
            /** ISO 8601 */
            'voided_at' => $this->voided_at?->toIso8601String(),
            'voided_by_user_id' => $this->voided_by_user_id,
            /** Summary (display fields only; null when you may not open it). */
            'voided_by' => Summaries::user($this->resource->voidedBy, self::viewerOf($request)),
            'void_reason' => $this->void_reason,
            /** Security audit G-04: a device punch outside the accepted window waits for HR (not applied while true). */
            'is_quarantined' => $this->quarantined_at !== null && $this->quarantine_released_at === null && $this->voided_at === null,
            /** backdated | future | own_device (G-45), null when never quarantined. */
            'quarantine_reason' => $this->quarantine_reason,
            /** ISO 8601 */
            'quarantined_at' => $this->quarantined_at?->toIso8601String(),
            'quarantine_released_at' => $this->quarantine_released_at?->toIso8601String(),
            'quarantine_released_by_user_id' => $this->quarantine_released_by_user_id,
            /** Summary (display fields only; null when you may not open it). */
            'quarantine_released_by' => Summaries::user($this->resource->quarantineReleasedBy, self::viewerOf($request)),
            /** H-16: the device's offline period for a quarantined batch: last contact before → delivered at (ISO 8601). */
            'device_offline_since' => $this->quarantine_device_offline_since?->toIso8601String(),
            'delivered_at' => $this->quarantined_at === null ? null : $this->created_at?->toIso8601String(),
            'fingerprint_id' => $this->fingerprint_id,
            'device_id' => $this->device_id,
            /** B4-3 (quarantine list): the matched employee (null when the fingerprint matches nobody). */
            'employee' => $this->whenLoaded('employee', fn (): ?array => $this->employee === null ? null : ['id' => $this->employee->id, 'name' => $this->employee->translatedName()]),
            /** B4-3 (quarantine list): the device that pushed it (null for imports / manual punches). */
            'device' => $this->whenLoaded('device', fn (): ?array => $this->device === null ? null : ['id' => $this->device->id, 'name' => $this->device->name]),
        ];
    }

    /**
     * AuthorizesQuarantineReview + ReviewQuarantinedPunch: attendance.manage, never one's own punch (H-04) nor a punch of a device
     * one set up (G-46); a 'device_pending' punch is released only by approving its device.
     *
     * @return array{release: bool, void: bool}
     */
    private function quarantineAbilities(Request $request): array
    {
        $user = $request->user();
        $punch = $this->resource;

        if (! $user instanceof User || ! $punch instanceof AttendancePunch || ! $punch->isInQuarantine()) {
            return ['release' => false, 'void' => false];
        }

        $device = $punch->device_id === null ? null : AttendanceDevice::query()->find($punch->device_id);
        $allowed = ! ($device instanceof AttendanceDevice && $device->isSetUpBy($user))
            && ($punch->employee_id === null
                ? $user->can(Permission::AttendanceManage->value)
                : OwnRecordGuard::mayActOn($user, $punch->employee_id, Permission::AttendanceManage));

        return ['release' => $allowed && $punch->quarantine_reason !== 'device_pending', 'void' => $allowed];
    }
}
