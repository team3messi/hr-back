<?php

declare(strict_types=1);

namespace Modules\Workflow\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Workflow\Models\ApprovalInstanceStep;

/**
 * One step of a request (snapshot of the chain step, its approver and its decision).
 *
 * @mixin ApprovalInstanceStep
 */
final class ApprovalStepResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'position' => $this->position,
            /** e.g. "Awaiting department manager", in the request language. */
            'label' => $this->translatedLabel(),
            'approver_kind' => $this->approver_kind,
            'approver_role' => $this->approver_role,
            /** waiting | pending | approved | rejected | skipped */
            'status' => $this->status,
            /** The manager the step is assigned to (department_manager steps), or null. */
            'assigned_employee' => $this->whenLoaded('assignedEmployee', fn () => $this->assignedEmployee === null ? null : new EmployeeSummaryResource($this->assignedEmployee)),
            /** The role that decides (role steps, or a manager step that went up to Administration). */
            'assigned_role' => $this->assigned_role,
            'escalation_level' => $this->escalation_level,
            'activated_at' => $this->activated_at?->toIso8601String(),
            'remind_at' => $this->remind_at?->toIso8601String(),
            'escalate_at' => $this->escalate_at?->toIso8601String(),
            'decided_by' => $this->whenLoaded('decidedBy', fn () => $this->decidedBy === null ? null : ['id' => $this->decidedBy->id, 'name' => $this->decidedBy->name]),
            /** Set when a delegate decided on behalf of the assigned manager (R18). */
            'on_behalf_of' => $this->whenLoaded('onBehalfOf', fn () => $this->onBehalfOf === null ? null : new EmployeeSummaryResource($this->onBehalfOf)),
            /** Approval note or rejection reason. */
            'note' => $this->note,
            'decided_at' => $this->decided_at?->toIso8601String(),
            /** submitted_on_behalf | rejected | cancelled */
            'skip_reason' => $this->skip_reason,
        ];
    }
}
