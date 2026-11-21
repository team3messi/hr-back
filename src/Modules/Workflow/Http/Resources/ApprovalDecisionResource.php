<?php

declare(strict_types=1);

namespace Modules\Workflow\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Employees\Models\Employee;
use Modules\Workflow\Models\ApprovalEvent;

/**
 * One decision a user made. No request details, attachments or leave types (medical information stays in the
 * request's own module, behind its own access rules): open the request with `request_type` + `subject_id`.
 * The decision note may quote request details, so it is shown only to the decider and to requests.view_all holders
 * (a manager looking at a subordinate's log gets null); that manager sees the requester only within their own subtree.
 *
 * @mixin ApprovalEvent
 */
final class ApprovalDecisionResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $event = $this->resource;
        $instance = $event->instance;
        $step = $event->step;
        $english = app()->getLocale() === 'en';
        $type = __('approval_decisions.request_types.'.$instance->request_type->value);
        $stepLabel = $step === null ? null : ($english && $step->label_en !== null && $step->label_en !== '' ? $step->label_en : $step->label_ar);
        $principal = $event->relationLoaded('onBehalfOf') ? $event->getRelation('onBehalfOf') : null;
        // Decided per viewer by ListApprovalDecisions (once per page).
        $showNote = $event->getAttribute('viewer_sees_note') === true;
        $showEmployee = $event->getAttribute('viewer_sees_employee') === true;

        return [
            'id' => $event->id,
            /** approved | rejected */
            'decision' => $event->type->value,
            /** Null for a manager viewing a subordinate's log (the note may quote request details). */
            'note' => $showNote ? $event->note : null,
            'decided_at' => $event->occurred_at->toIso8601String(),
            'request' => [
                'id' => $instance->id,
                /** leave | administrative_need | fingerprint_correction | store_item | memo */
                'request_type' => $instance->request_type->value,
                /** Open the details with that module's endpoint. */
                'subject_id' => $instance->subject_id,
                /** e.g. "Leave request: Department manager". */
                'label' => __('approval_decisions.label', ['type' => is_string($type) ? $type : $instance->request_type->value, 'step' => $stepLabel ?? '-']),
                'status' => $instance->status->value,
            ],
            /** The employee the request was about; null for a manager viewing a subordinate's log outside their subtree. */
            'employee' => $showEmployee ? [
                'id' => $instance->requester->id,
                'employee_number' => $instance->requester->employee_number,
                'name' => $instance->requester->translatedName(),
            ] : null,
            /** Set when the decision was made as a delegate: the manager they acted for. */
            'on_behalf_of' => $principal instanceof Employee ? ['id' => $principal->id, 'name' => $principal->translatedName()] : null,
        ];
    }
}
