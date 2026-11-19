<?php

declare(strict_types=1);

namespace Modules\Workflow\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Identity\Models\User;
use Modules\Workflow\Models\ApprovalInstanceStep;
use Modules\Workflow\Services\StepAuthority;

/**
 * A step waiting for the current user's decision, with a summary of its request.
 *
 * @mixin ApprovalInstanceStep
 */
final class InboxItemResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $instance = $this->instance;
        $user = $request->user();

        return [
            'step' => new ApprovalStepResource($this->resource),
            /** assignee | delegate | role: why I can decide this step. */
            'acting_as' => $user instanceof User ? app(StepAuthority::class)->actingAs($user, $this->resource) : null,
            'request' => [
                'id' => $instance->id,
                /** leave | administrative_need: open the details with that module's endpoint and `subject_id`. */
                'request_type' => $instance->request_type,
                'subject_id' => $instance->subject_id,
                'status' => $instance->status,
                'requester' => [
                    ...(new EmployeeSummaryResource($instance->requester))->toArray($request),
                    'department' => ['id' => $instance->requester->department->id, 'name' => $instance->requester->department->name],
                ],
                'submitted_by' => $instance->submitter === null ? null : ['id' => $instance->submitter->id, 'name' => $instance->submitter->name],
                'submitted_at' => $instance->submitted_at->toIso8601String(),
            ],
        ];
    }
}
