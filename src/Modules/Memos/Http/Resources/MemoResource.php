<?php

declare(strict_types=1);

namespace Modules\Memos\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Identity\Models\User;
use Modules\Memos\Models\Memo;
use Modules\Memos\Services\MemoAbilities;
use Modules\Requests\Http\Resources\AttachmentResource;
use Modules\Shared\Http\Resources\LoadsSummaries;
use Modules\Shared\Support\Summaries;
use Modules\Workflow\Http\Resources\ApprovalInstanceResource;
use Modules\Workflow\Http\Resources\EmployeeSummaryResource;

/** @mixin Memo */
final class MemoResource extends JsonResource
{
    use LoadsSummaries;

    /** @return list<string> */
    protected static function summaryRelations(): array
    {
        return ['submittedBy.employee'];
    }

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $this->loadSummaries();

        return [
            'id' => $this->id,
            /** F3: true ⇔ POST memos/{id}/withdraw answers 2xx now. */
            'abilities' => MemoAbilities::forMemo($request->user() instanceof User ? $request->user() : null, $this->resource),
            'number' => $this->number,
            'employee' => $this->whenLoaded('employee', fn () => new EmployeeSummaryResource($this->employee)),
            /** leave | problem */
            'type' => $this->type,
            'subject' => $this->subject,
            'body' => $this->body,
            'leave' => $this->type->value === 'leave' ? [
                'leave_type_id' => $this->leave_type_id,
                'starts_on' => $this->starts_on?->toDateString(),
                'ends_on' => $this->ends_on?->toDateString(),
                'starts_at' => $this->starts_at === null ? null : substr($this->starts_at, 0, 5),
                'ends_at' => $this->ends_at === null ? null : substr($this->ends_at, 0, 5),
            ] : null,
            /** pending | converted | rejected | cancelled */
            'status' => $this->status,
            'awaiting' => $this->whenLoaded('approvalInstance', fn (): ?string => $this->awaitingLabel()),
            /** After conversion: the approved leave request, or the issue. */
            'converted_leave_request_id' => $this->converted_leave_request_id,
            'converted_issue_id' => $this->converted_issue_id,
            'submitted_by_user_id' => $this->submitted_by_user_id,
            /** Summary (display fields only; null when you may not open it). */
            'submitted_by' => Summaries::user($this->resource->submittedBy, self::viewerOf($request)),
            'created_at' => $this->created_at?->toIso8601String(),
            'attachments' => AttachmentResource::collection($this->whenLoaded('attachments')),
            'approval' => $this->when(
                $this->relationLoaded('approvalInstance') && $this->approvalInstance?->relationLoaded('events') === true,
                fn () => $this->approvalInstance === null ? null : new ApprovalInstanceResource($this->approvalInstance),
            ),
        ];
    }
}
