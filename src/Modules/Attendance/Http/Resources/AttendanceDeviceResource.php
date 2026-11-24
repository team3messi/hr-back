<?php

declare(strict_types=1);

namespace Modules\Attendance\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Gate;
use Modules\Attendance\Actions\ApproveAttendanceDevice;
use Modules\Attendance\Models\AttendanceDevice;
use Modules\Identity\Models\User;
use Modules\Shared\Http\Resources\LoadsSummaries;
use Modules\Shared\Support\Summaries;

/** @mixin AttendanceDevice */
final class AttendanceDeviceResource extends JsonResource
{
    use LoadsSummaries;

    /** @return list<string> */
    protected static function summaryRelations(): array
    {
        return ['approvedBy.employee', 'registeredBy.employee', 'allowedIpsChangedBy.employee'];
    }

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $this->loadSummaries();

        $viewer = $request->user();
        $viewer = $viewer instanceof User ? $viewer : null;

        return [
            'id' => $this->id,
            /** F3: true ⇔ PATCH attendance/devices/{id} | POST …/approve answers 2xx now. */
            'abilities' => [
                'update' => $viewer !== null && Gate::forUser($viewer)->allows('update', $this->resource),
                // Approving an approved device is an idempotent 200 (M-4); never the registrant / last IP changer (G-46).
                'approve' => $viewer !== null && ApproveAttendanceDevice::mayApprove($viewer, $this->resource),
            ],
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
            /** Summary (display fields only; null when you may not open it). */
            'approved_by' => Summaries::user($this->resource->approvedBy, self::viewerOf($request)),
            'approved_at' => $this->approved_at?->toIso8601String(),
            'registered_by_user_id' => $this->registered_by_user_id,
            /** Summary (display fields only; null when you may not open it). */
            'registered_by' => Summaries::user($this->resource->registeredBy, self::viewerOf($request)),
            'allowed_ips_changed_by_user_id' => $this->allowed_ips_changed_by_user_id,
            /** Summary (display fields only; null when you may not open it). */
            'allowed_ips_changed_by' => Summaries::user($this->resource->allowedIpsChangedBy, self::viewerOf($request)),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
