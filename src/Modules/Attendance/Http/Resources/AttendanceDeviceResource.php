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
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
