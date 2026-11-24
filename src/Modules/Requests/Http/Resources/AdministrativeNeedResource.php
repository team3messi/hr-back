<?php

declare(strict_types=1);

namespace Modules\Requests\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Identity\Models\User;
use Modules\Requests\Models\AdministrativeNeed;
use Modules\Requests\Services\RequestAbilities;
use Modules\Workflow\Http\Resources\ApprovalInstanceResource;
use Modules\Workflow\Http\Resources\EmployeeSummaryResource;

/** @mixin AdministrativeNeed */
final class AdministrativeNeedResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            /** F3: true ⇔ POST administrative-needs/{id}/withdraw answers 2xx now. */
            'abilities' => RequestAbilities::forNeed($request->user() instanceof User ? $request->user() : null, $this->resource),
            'employee' => $this->whenLoaded('employee', fn () => new EmployeeSummaryResource($this->employee)),
            'title' => $this->title,
            'description' => $this->description,
            /** pending | completed | rejected | cancelled */
            'status' => $this->status,
            /**
             * Status label in the request language.
             *
             * @var string
             */
            'status_label' => __($this->status->labelKey()),
            /** While pending: who it is waiting for, e.g. "Awaiting department manager". */
            'awaiting' => $this->whenLoaded('approvalInstance', fn (): ?string => $this->awaitingLabel()),
            /** Administration's note when completing it. */
            'completion_note' => $this->completion_note,
            'completed_by' => $this->whenLoaded('completedBy', fn (): ?array => $this->completedBy === null ? null : ['id' => $this->completedBy->id, 'name' => $this->completedBy->name]),
            /** ISO 8601 */
            'completed_at' => $this->completed_at?->toIso8601String(),
            /** The user who submitted it (a manager when submitted on behalf, D4). */
            'submitted_by' => $this->whenLoaded('submittedBy', fn (): ?array => $this->submittedBy === null ? null : ['id' => $this->submittedBy->id, 'name' => $this->submittedBy->name]),
            /** ISO 8601 */
            'created_at' => $this->created_at?->toIso8601String(),
            'attachments' => AttachmentResource::collection($this->whenLoaded('attachments')),
            /** Approval steps (with decisions and the rejection reason) and the timeline (detail view only). */
            'approval' => $this->when(
                $this->relationLoaded('approvalInstance') && $this->approvalInstance?->relationLoaded('events') === true,
                fn () => $this->approvalInstance === null ? null : new ApprovalInstanceResource($this->approvalInstance),
            ),
        ];
    }
}
