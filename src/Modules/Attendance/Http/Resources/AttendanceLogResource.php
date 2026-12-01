<?php

declare(strict_types=1);

namespace Modules\Attendance\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Attendance\Models\AttendancePunch;

/**
 * A raw stored punch.
 *
 * @mixin AttendancePunch
 */
final class AttendanceLogResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            /** The fingerprint ID; null for a manual punch of an employee without one. */
            'fingerprint_id' => $this->fingerprint_id,
            /** ISO 8601 (Asia/Baghdad). */
            'punch_time' => $this->punched_at->toIso8601String(),
            'employee_id' => $this->employee_id,
            /** device | import | manual | correction */
            'source' => $this->source,
            'import_batch_id' => $this->import_batch_id,
            'is_voided' => $this->voided_at !== null,
        ];
    }
}
