<?php

declare(strict_types=1);

namespace Modules\Attendance\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Attendance\Models\AttendancePunch;

/**
 * A punch, voided ones included (flagged): punches are never deleted (T5). The raw device record is not exposed.
 *
 * @mixin AttendancePunch
 */
final class AttendancePunchResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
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
            'is_voided' => $this->voided_at !== null,
            /** ISO 8601 */
            'voided_at' => $this->voided_at?->toIso8601String(),
            'voided_by_user_id' => $this->voided_by_user_id,
            'void_reason' => $this->void_reason,
        ];
    }
}
