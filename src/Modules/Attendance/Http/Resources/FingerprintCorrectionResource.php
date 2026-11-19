<?php

declare(strict_types=1);

namespace Modules\Attendance\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Attendance\Models\FingerprintCorrection;
use Modules\Workflow\Http\Resources\ApprovalInstanceResource;
use Modules\Workflow\Http\Resources\EmployeeSummaryResource;

/** @mixin FingerprintCorrection */
final class FingerprintCorrectionResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'employee' => $this->whenLoaded('employee', fn () => new EmployeeSummaryResource($this->employee)),
            /** Y-m-d */
            'date' => $this->date->toDateString(),
            /** HH:MM or null */
            'requested_in' => $this->requested_in === null ? null : substr($this->requested_in, 0, 5),
            'requested_out' => $this->requested_out === null ? null : substr($this->requested_out, 0, 5),
            'requested_out_next_day' => $this->requested_out_next_day,
            'reason' => $this->reason,
            /** pending | approved | rejected | cancelled */
            'status' => $this->status,
            'status_label' => __('attendance_corrections.statuses.'.$this->status->value),
            /** While pending: who it is waiting for. */
            'awaiting' => $this->whenLoaded('approvalInstance', fn (): ?string => $this->awaitingLabel()),
            'submitted_by' => $this->whenLoaded('submittedBy', fn (): ?array => $this->submittedBy === null ? null : ['id' => $this->submittedBy->id, 'name' => $this->submittedBy->name]),
            /** ISO 8601 */
            'created_at' => $this->created_at?->toIso8601String(),
            /** The punches added on approval (detail view). */
            'punches' => AttendancePunchResource::collection($this->whenLoaded('punches')),
            /** Approval steps and timeline (detail view). */
            'approval' => $this->when(
                $this->relationLoaded('approvalInstance') && $this->approvalInstance?->relationLoaded('events') === true,
                fn () => $this->approvalInstance === null ? null : new ApprovalInstanceResource($this->approvalInstance),
            ),
        ];
    }
}
