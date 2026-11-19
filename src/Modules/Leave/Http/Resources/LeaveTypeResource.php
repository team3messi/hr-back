<?php

declare(strict_types=1);

namespace Modules\Leave\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Leave\Models\LeaveType;

/** @mixin LeaveType */
final class LeaveTypeResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            /** System types only: annual, sick, unpaid, maternity, hourly; null for HR-created types. */
            'code' => $this->code,
            /** Name in the request locale (falls back to Arabic). */
            'name' => $this->name,
            'name_ar' => $this->name_ar,
            'name_en' => $this->name_en,
            'unit' => $this->unit,
            'counting' => $this->counting,
            'balance_mode' => $this->balance_mode,
            'allows_half_day' => $this->allows_half_day,
            'carry_over_max' => $this->carry_over_max,
            'max_per_request' => $this->max_per_request,
            'fixed_per_request' => $this->fixed_per_request,
            'min_per_request_minutes' => $this->min_per_request_minutes,
            'max_per_request_minutes' => $this->max_per_request_minutes,
            'step_minutes' => $this->step_minutes,
            'gender' => $this->gender,
            'attachment_required_over' => $this->attachment_required_over,
            'attachment_document_type_id' => $this->attachment_document_type_id,
            'attachment_restricted' => $this->attachment_restricted,
            'min_notice_working_days' => $this->min_notice_working_days,
            'late_submission_working_days' => $this->late_submission_working_days,
            'same_day_only' => $this->same_day_only,
            'start_after_today' => $this->start_after_today,
            'is_active' => $this->is_active,
            'is_system' => $this->is_system,
        ];
    }
}
