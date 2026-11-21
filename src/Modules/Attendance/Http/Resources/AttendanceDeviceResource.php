<?php

declare(strict_types=1);

namespace Modules\Attendance\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Attendance\Models\AttendanceDevice;

/** @mixin AttendanceDevice */
final class AttendanceDeviceResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'serial_number' => $this->serial_number,
            'name' => $this->name,
            'location' => $this->location,
            /** IPs / CIDR ranges allowed to push; null = any address. */
            'allowed_ips' => $this->allowed_ips,
            'is_active' => $this->is_active,
            /** Last accepted request from the device (ISO 8601), null = never connected. */
            'last_seen_at' => $this->last_seen_at?->toIso8601String(),
            /** G-46: pending | approved. While pending (new device, or allowed IPs changed), every punch is quarantined. */
            'approval_status' => $this->approval_status,
            'approved_by_user_id' => $this->approved_by_user_id,
            'approved_at' => $this->approved_at?->toIso8601String(),
            'registered_by_user_id' => $this->registered_by_user_id,
            'allowed_ips_changed_by_user_id' => $this->allowed_ips_changed_by_user_id,
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
