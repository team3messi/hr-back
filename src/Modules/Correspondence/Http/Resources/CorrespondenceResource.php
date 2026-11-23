<?php

declare(strict_types=1);

namespace Modules\Correspondence\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Correspondence\Models\Correspondence;
use Modules\Correspondence\Models\CorrespondenceAssignee;
use Modules\Correspondence\Models\CorrespondenceConcern;
use Modules\Correspondence\Services\CorrespondenceAccess;
use Modules\Identity\Models\User;

/** @mixin Correspondence */
final class CorrespondenceResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $viewer = $request->user();
        $viewer = $viewer instanceof User ? $viewer : null;
        $access = app(CorrespondenceAccess::class);
        $manage = $viewer !== null && $access->mayManage($viewer, $this->resource);
        $work = $viewer !== null && $access->mayWork($viewer, $this->resource);
        $open = ! $this->isClosed();
        $reply = $this->in_reply_to_id !== null && $this->relationLoaded('inReplyTo') && $this->inReplyTo !== null
            && $viewer !== null && $access->mayView($viewer, $this->inReplyTo) ? $this->inReplyTo : null;

        return [
            'id' => $this->id,
            /**
             * update / assign: PATCH, POST assign | unassign (HR); set_status: POST status in_progress | closed (HR, assignees);
             * reopen: POST status in_progress on a closed letter (HR); comment / attach: POST comments | attachments.
             */
            'abilities' => [
                'update' => $manage && $open,
                'assign' => $manage && $open,
                'set_status' => $work && $open,
                'reopen' => $manage && ! $open,
                'comment' => $work && $open,
                'attach' => $work && $open,
            ],
            /** IN-YYYY-NNNN / OUT-YYYY-NNNN */
            'number' => $this->number,
            /** incoming | outgoing */
            'direction' => $this->direction->value,
            'year' => $this->year,
            'external_reference' => $this->external_reference,
            'letter_date' => $this->letter_date->toDateString(),
            'registered_on' => $this->registered_on->toDateString(),
            'counterparty' => $this->counterparty,
            'subject' => $this->subject,
            'summary' => $this->summary,
            'is_confidential' => $this->is_confidential,
            /** registered | assigned | in_progress | closed */
            'status' => $this->status->value,
            'due_on' => $this->due_on?->toDateString(),
            'overdue' => $this->isOverdue(),
            'closed_at' => $this->closed_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
            'created_by' => $this->whenLoaded('createdBy', fn (): array => [
                'id' => $this->createdBy->id,
                'name' => $this->createdBy->employee?->translatedName() ?? $this->createdBy->name,
            ]),
            /** CO5: ABSENT unless you also see the letter it answers. */
            'in_reply_to' => $this->when($reply !== null, fn (): array => ['id' => $reply?->id, 'number' => $reply?->number, 'direction' => $reply?->direction->value]),
            /** CO5 (detail): the replies you see. */
            'replies' => $this->whenLoaded('replies', fn (): array => $this->replies
                ->filter(fn (Correspondence $r): bool => $viewer !== null && $access->mayView($viewer, $r))
                ->map(fn (Correspondence $r): array => ['id' => $r->id, 'number' => $r->number, 'direction' => $r->direction->value])->values()->all()),
            /** The active assignees. */
            'assignees' => $this->whenLoaded('activeAssignees', fn (): array => $this->activeAssignees->map(fn (CorrespondenceAssignee $a): array => [
                'user_id' => $a->user_id,
                'name' => $a->user->employee?->translatedName() ?? $a->user->name,
                'assigned_at' => $a->assigned_at->toIso8601String(),
            ])->all()),
            /** C4 (HR only, detail): the employees the letter concerns. */
            'concerns' => $this->when($manage && $this->relationLoaded('concerns'), fn (): array => $this->concerns->map(fn (CorrespondenceConcern $c): array => [
                'employee_id' => $c->employee_id,
                'name' => $c->employee->translatedName(),
            ])->all()),
            'comments' => CorrespondenceCommentResource::collection($this->whenLoaded('comments')),
            'attachments' => CorrespondenceAttachmentResource::collection($this->whenLoaded('attachments')),
        ];
    }
}
