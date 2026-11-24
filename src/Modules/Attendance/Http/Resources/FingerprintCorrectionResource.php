<?php

declare(strict_types=1);

namespace Modules\Attendance\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Gate;
use Modules\Attendance\Enums\CorrectionStatus;
use Modules\Attendance\Models\FingerprintCorrection;
use Modules\Identity\Models\User;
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
            /** F3: true ⇔ POST attendance/corrections/{id}/withdraw answers 2xx now. */
            'abilities' => ['withdraw' => $this->canWithdraw($request)],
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
            /**
             * `status` as text in the request's language (V28); a label, not a code.
             *
             * @var string
             */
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

    /** WithdrawCorrectionRequest + WithdrawFingerprintCorrection: the employee or submitter, while pending on the engine. */
    private function canWithdraw(Request $request): bool
    {
        $user = $request->user();
        $correction = $this->resource;

        return $user instanceof User
            && $correction->status === CorrectionStatus::Pending
            && Gate::forUser($user)->allows('withdraw', $correction)
            && $correction->approvalInstance()->exists();
    }
}
