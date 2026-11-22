<?php

declare(strict_types=1);

namespace Modules\Workflow\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Workflow\Models\ApprovalInstanceStep;

/**
 * One pending approval step for oversight (dashboard). Names the request by type and id only: no leave type, reason
 * or other detail (restricted leave stays hidden from managers by construction).
 *
 * @property ApprovalInstanceStep $resource
 */
final class PendingApprovalResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $step = $this->resource;
        $instance = $step->instance;

        return [
            'step' => [
                'id' => $step->id,
                'position' => $step->position,
                /** Who must decide: a person (`assigned_employee`) or a role (`assigned_role`). */
                'assigned_role' => $step->assigned_role,
                'assigned_employee' => $step->assignedEmployee === null ? null : ['id' => $step->assignedEmployee->id, 'name' => $step->assignedEmployee->translatedName()],
                'activated_at' => $step->activated_at?->toIso8601String(),
                /** The step's deadline (null: none). Past it, the step is overdue. */
                'escalate_at' => $step->escalate_at?->toIso8601String(),
                'overdue' => $step->escalate_at !== null && $step->escalate_at->isPast(),
            ],
            'request' => [
                'type' => $instance->request_type->value,
                /** The request's own id (e.g. the leave request id). */
                'id' => $instance->subject_id,
                'submitted_at' => $instance->submitted_at->toIso8601String(),
                'requester' => [
                    'id' => $instance->requester->id,
                    'name' => $instance->requester->translatedName(),
                    'department' => ['id' => $instance->requester->department->id, 'name' => $instance->requester->department->name],
                ],
            ],
        ];
    }
}
