<?php

declare(strict_types=1);

namespace Modules\Workflow\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Workflow\Models\ApprovalInstance;

/**
 * A request's approval: status, steps and (when loaded) its timeline. Request modules embed it in their own
 * show responses (load `steps.assignedEmployee`, `steps.decidedBy`, `steps.onBehalfOf`, `events.actor`).
 *
 * @mixin ApprovalInstance
 */
final class ApprovalInstanceResource extends JsonResource
{
    private bool $maskNotes = false;

    private ?string $noteAuthorId = null;

    /**
     * P-B09 / H-17: show only the step and timeline notes written by this user (none when null), and no cancel
     * reason. For a viewer who may not see the request's restricted (medical) details.
     */
    public function onlyNotesBy(?string $userId): self
    {
        $this->maskNotes = true;
        $this->noteAuthorId = $userId;

        return $this;
    }

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'request_type' => $this->request_type,
            'subject_id' => $this->subject_id,
            /** pending | approved | rejected | cancelled | completed */
            'status' => $this->status,
            /** Position of the step waiting for a decision (null when finished). */
            'current_position' => $this->current_position,
            'requester' => $this->whenLoaded('requester', fn () => new EmployeeSummaryResource($this->requester)),
            /** The user who submitted (differs from the requester for on-behalf submissions, D4). */
            'submitted_by' => $this->whenLoaded('submitter', fn () => $this->submitter === null ? null : ['id' => $this->submitter->id, 'name' => $this->submitter->name]),
            'submitted_at' => $this->submitted_at->toIso8601String(),
            'finished_at' => $this->finished_at?->toIso8601String(),
            'cancel_reason' => $this->maskNotes ? null : $this->cancel_reason,
            'steps' => $this->maskNotes
                ? $this->whenLoaded('steps', fn (): array => $this->maskedSteps())
                : ApprovalStepResource::collection($this->whenLoaded('steps')),
            'timeline' => $this->maskNotes
                ? $this->whenLoaded('events', fn (): array => $this->maskedTimeline())
                : ApprovalEventResource::collection($this->whenLoaded('events')),
        ];
    }

    /**
     * The steps with the notes masked (a foreach body, so the OpenAPI document gets the item shape).
     *
     * @return list<ApprovalStepResource>
     */
    private function maskedSteps(): array
    {
        $rows = [];

        foreach ($this->steps as $step) {
            $rows[] = (new ApprovalStepResource($step))->noteOnlyBy($this->noteAuthorId);
        }

        return $rows;
    }

    /**
     * The timeline with the notes masked (a foreach body, so the OpenAPI document gets the item shape).
     *
     * @return list<ApprovalEventResource>
     */
    private function maskedTimeline(): array
    {
        $rows = [];

        foreach ($this->events as $event) {
            $rows[] = (new ApprovalEventResource($event))->noteOnlyBy($this->noteAuthorId);
        }

        return $rows;
    }
}
