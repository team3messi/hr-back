<?php

declare(strict_types=1);

namespace Modules\Leave\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Identity\Models\User;
use Modules\Leave\Enums\DayPart;
use Modules\Leave\Models\LeaveRequest;
use Modules\Leave\Services\LeaveRequestAbilities;
use Modules\Requests\Http\Resources\AttachmentResource;
use Modules\Shared\Http\Resources\LoadsSummaries;
use Modules\Shared\Support\Summaries;
use Modules\Workflow\Http\Resources\ApprovalInstanceResource;
use Modules\Workflow\Models\ApprovalInstance;

/**
 * A leave request. E5: for restricted (sick, maternity) types, `reason` is null for everyone except the
 * employee and leave.view_all, and restricted attachments show only {id, restricted} (AttachmentResource).
 * H-17 / P-B09: those other viewers (managers, approvers) also see the type as plain "leave" (id and code null)
 * and, in the approval, only the notes they wrote themselves.
 *
 * @mixin LeaveRequest
 */
final class LeaveRequestResource extends JsonResource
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

        $viewer = $request->user();
        $viewer = $viewer instanceof User ? $viewer : null;
        $leave = $this->resource;
        $seesType = ! $leave->relationLoaded('leaveType') || $leave->typeVisibleTo($viewer);

        return [
            'id' => $leave->id,
            /** F3: what you may do on this request now (true ⇔ the action route answers 2xx). */
            'abilities' => LeaveRequestAbilities::for($viewer, $leave),
            'employee' => $this->whenLoaded('employee', fn (): array => [
                'id' => $leave->employee->id,
                'employee_number' => $leave->employee->employee_number,
                'name' => $leave->employee->translatedName(),
                'department' => $leave->employee->relationLoaded('department')
                    ? ['id' => $leave->employee->department->id, 'name' => $leave->employee->department->name]
                    : null,
            ]),
            /** id and code are null, name is "Leave", for a restricted type the viewer may not see (H-17). */
            'leave_type' => $this->whenLoaded('leaveType', fn (): array => $leave->leaveType->shapeFor($seesType)),
            /** pending | approved | rejected | cancelled | completed */
            'status' => $leave->status,
            /**
             * `status` as text in the request's language (V28); a label, not a code.
             *
             * @var string
             */
            'status_label' => __('leave.statuses.'.$leave->status->value),
            /** While pending: who it waits for, e.g. "Awaiting department manager". */
            'awaiting' => $this->whenLoaded('approvalInstance', fn (): ?string => $leave->approvalInstance instanceof ApprovalInstance
                ? $leave->approvalInstance->currentStep()?->translatedLabel()
                : null),
            'starts_on' => $leave->starts_on->toDateString(),
            'ends_on' => $leave->ends_on->toDateString(),
            /** The end date before HR shortened it (null if never shortened). */
            'original_ends_on' => $leave->original_ends_on?->toDateString(),
            /** full (day leave) or hours (hourly leave). */
            'day_part' => $leave->day_part,
            /** HH:MM, hourly leave only. */
            'starts_at' => $leave->starts_at === null ? null : substr($leave->starts_at, 0, 5),
            'ends_at' => $leave->ends_at === null ? null : substr($leave->ends_at, 0, 5),
            /** Counted days, or minutes for hourly leave (active days only: refunds lower it). */
            'amount' => $leave->amount,
            /** Null when hidden from the viewer (E5). */
            'reason' => $leave->reasonVisibleTo($viewer) ? $leave->reason : null,
            /** Recorded directly by HR: approved without an approval chain. */
            'recorded_by_hr' => $leave->recorded_by_hr,
            'submitted_by_user_id' => $leave->submitted_by_user_id,
            /** Summary (display fields only; null when you may not open it). */
            'submitted_by' => Summaries::user($this->resource->submittedBy, self::viewerOf($request)),
            /** "Report attached: yes/no" (E5), visible to everyone who sees the request. */
            'has_attachment' => $this->whenLoaded('attachments', fn (): bool => $leave->attachments->isNotEmpty()),
            /** The type requires a document for this request (final approval waits for it, E5). Null when the type is hidden (H-17). */
            'attachment_required' => $this->whenLoaded('leaveType', fn (): ?bool => $seesType ? $leave->requiresAttachment() : null),
            'attachments' => AttachmentResource::collection($this->whenLoaded('attachments')),
            /** Active counted days (detail view). */
            'days' => $this->whenLoaded('days', fn (): array => self::days($leave)),
            /** Approval steps and timeline (detail view; null for HR-recorded leave). */
            'approval' => $this->when(
                $leave->relationLoaded('approvalInstance') && $leave->approvalInstance?->relationLoaded('events') === true,
                fn () => $leave->approvalInstance === null ? null : ($seesType
                    ? new ApprovalInstanceResource($leave->approvalInstance)
                    : (new ApprovalInstanceResource($leave->approvalInstance))->onlyNotesBy($viewer?->id)),
            ),
            'created_at' => $leave->created_at?->toIso8601String(),
        ];
    }

    /**
     * The active counted days (a foreach body, so the OpenAPI document gets the item shape).
     *
     * @return list<array{date: string, part: DayPart, amount: float}>
     */
    private static function days(LeaveRequest $leave): array
    {
        $rows = [];

        foreach ($leave->days as $day) {
            if ($day->is_active) {
                $rows[] = [
                    /** Y-m-d */
                    'date' => $day->date->toDateString(),
                    /** @var 'full'|'hours' */
                    'part' => $day->part,
                    /** @var float */
                    'amount' => $day->amount,
                ];
            }
        }

        return $rows;
    }
}
