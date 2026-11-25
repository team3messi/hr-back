<?php

declare(strict_types=1);

namespace Modules\Workflow\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Identity\Models\User;
use Modules\Workflow\Contracts\SummarizesForInbox;
use Modules\Workflow\Enums\ApproverKind;
use Modules\Workflow\Enums\InstanceStatus;
use Modules\Workflow\Enums\StepStatus;
use Modules\Workflow\Models\ApprovalInstanceStep;
use Modules\Workflow\Services\StepAuthority;
use Modules\Workflow\Services\StepFacts;

/**
 * A step waiting for the current user's decision, with a summary of its request.
 *
 * @mixin ApprovalInstanceStep
 */
final class InboxItemResource extends JsonResource
{
    /** Prefetched by the inbox for the whole page (no queries per row); null = StepAuthority queries live. */
    public ?StepFacts $facts = null;

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $instance = $this->instance;
        $user = $request->user();
        $actingAs = $user instanceof User ? app(StepAuthority::class)->actingAs($user, $this->resource, $this->facts) : null;
        // F3 (M-2: approval steps have no show route): the engine decides only a pending step of a pending request.
        $decidable = $actingAs !== null && $this->resource->status === StepStatus::Pending && $instance->status === InstanceStatus::Pending;

        $subject = $instance->subject;
        $summary = $subject instanceof SummarizesForInbox ? $subject : null;
        $viewer = $user instanceof User ? $user : null;

        return [
            /** The step waiting for me (decide it with POST approval-steps/{step_id}/approve | reject). */
            'step_id' => $this->resource->id,
            /** F3: true ⇔ POST approval-steps/{id}/approve | reject would answer 2xx (with a valid body). */
            'abilities' => ['approve' => $decidable, 'reject' => $decidable],
            /** The request record's id (its type is in `subject.type`). */
            'subject_id' => $instance->subject_id,
            /**
             * The step's status (always `pending` in the inbox).
             *
             * @var 'pending'
             */
            'status' => $this->resource->status->value,
            /**
             * The request type (names in `GET labels`).
             *
             * @var 'leave'|'administrative_need'|'fingerprint_correction'|'store_item'|'memo'
             */
            'request_type' => $instance->request_type,
            /**
             * The request's document number (item requests `IR-…`, memos `MM-…`); null for leave requests, administrative
             * needs and fingerprint corrections, which have none.
             *
             * @var string|null
             */
            'reference' => $summary?->inboxReference(),
            /**
             * A short summary line in the request language, built only from what this approver may see (a restricted
             * leave type shows as "Leave"; never a salary or confidential content). Leave: "<type>: 3 days,
             * 2026-12-01 → 2026-12-03"; item request: "<n> items"; administrative need: its title; fingerprint
             * correction: "<date>: punch correction"; memo: its subject.
             *
             * @var string
             */
            'title' => $summary?->inboxTitle($viewer) ?? '',
            /**
             * The requester (`employee_id` = `id`) and their current department (names in the request language).
             *
             * @var array{employee_id: string, id: string, name: string, department: array{id: string, name: string}}
             */
            'requester' => [
                'employee_id' => $instance->requester->id,
                'id' => $instance->requester->id,
                'name' => $instance->requester->translatedName(),
                'department' => ['id' => $instance->requester->department->id, 'name' => $instance->requester->department->name],
            ],
            /** ISO 8601 */
            'submitted_at' => $instance->submitted_at->toIso8601String(),
            /**
             * The step waiting for me: its label (request language) and approver kind (`department_manager` or `role`).
             *
             * @var array{id: string, label: string, approver_kind: string}
             */
            'current_step' => [
                'id' => $this->resource->id,
                'label' => $this->resource->translatedLabel(),
                'approver_kind' => $this->resource->approver_kind->value,
            ],
            /**
             * The request record, to open its detail page: `type` = `leave_request` | `item_request` |
             * `administrative_need` | `fingerprint_correction` | `memo`.
             *
             * @var array{type: string, id: string}
             */
            'subject' => ['type' => $instance->subject_type, 'id' => $instance->subject_id],
            /**
             * The step: `position`, `label` (request language), `kind` (`department_manager`, or the deciding role for a role
             * step, e.g. `hr`), plus the full step fields.
             */
            'step' => [
                ...(new ApprovalStepResource($this->resource))->toArray($request),
                'kind' => $this->resource->approver_kind === ApproverKind::Role ? ($this->resource->approver_role ?? ApproverKind::Role->value) : ApproverKind::DepartmentManager->value,
            ],
            /** assignee | delegate | role: why I can decide this step. */
            'acting_as' => $actingAs,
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
