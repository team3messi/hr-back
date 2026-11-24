<?php

declare(strict_types=1);

namespace Modules\Complaints\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Complaints\Contracts\ComplaintVisibility;
use Modules\Complaints\Enums\ComplaintPartyType;
use Modules\Complaints\Enums\ViewerRole;
use Modules\Complaints\Models\Complaint;
use Modules\Complaints\Models\ComplaintLevelChange;
use Modules\Complaints\Models\ComplaintParty;
use Modules\Complaints\Services\ComplaintAbilities;
use Modules\Identity\Models\User;

/**
 * One complaint, shaped by the viewer role:
 *  - complainant: own complaint: status, level, a role label (never the handler's name), subject, description,
 *    the accused, closing note;
 *  - handler: everything: the complainant (CP1), the accused with their forced levels, handler, history, deadlines;
 *  - disclosed: number, status, closing note and date only.
 *
 * @property array{complaint: Complaint, role: ViewerRole} $resource
 */
final class ComplaintResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $complaint = $this->resource['complaint'];
        $role = $this->resource['role'];

        $base = [
            'id' => $complaint->id,
            /** A random reference, CMP-XXXX-XXXX (H-19: no order or volume can be read from it). */
            'number' => $complaint->number,
            /** complainant | handler | disclosed: what this response contains. */
            'viewer_role' => $role,
            /** open | in_progress | closed */
            'status' => $complaint->status,
            'closing_note' => $complaint->isClosed() ? $complaint->closing_note : null,
            'closed_at' => $complaint->closed_at?->toIso8601String(),
            /**
             * F3: what this viewer may do on it now (UX only; every endpoint still checks). All false for `disclosed`.
             *
             * @var array{raise: bool, forward: bool, take: bool, assign: bool, close: bool, disclose: bool, messages: bool, attachments: bool, view_messages: bool, view_attachments: bool, view_access_log: bool}
             */
            'abilities' => ComplaintAbilities::for($complaint, $role),
        ];

        if ($role === ViewerRole::Disclosed) {
            return $base;
        }

        $shared = [
            ...$base,
            /** normal | confidential | very_confidential | ceo_accused */
            'level' => $complaint->level,
            /**
             * Who handles it, as a role label only ("Department manager", "Administration & HR", "CEO", "Deputy CEO"). (text in the request language)
             *
             * @var string
             */
            'handled_by' => __('complaints.channels.'.$complaint->channel->value),
            'subject' => $complaint->subject,
            'description' => $complaint->description,
            'accused' => $complaint->parties->map(fn (ComplaintParty $party): array => $this->party($party, $role === ViewerRole::Handler))->values()->all(),
            /** P-B02: null unless you may see the related complaint too. */
            'related_complaint_id' => $this->visibleRelatedId($request, $complaint),
            'submitted_at' => $complaint->submitted_at->toIso8601String(),
        ];

        if ($role !== ViewerRole::Handler) {
            return $shared;
        }

        $complainant = $complaint->complainant;

        return [
            ...$shared,
            'minimum_level' => $complaint->minimum_level,
            /** department_manager | hr | ceo | deputy_ceo */
            'channel' => $complaint->channel,
            'complainant' => [
                'id' => $complainant->id,
                'employee_number' => $complainant->employee_number,
                'name' => $complainant->translatedName(),
                'department' => $complaint->routingDepartment === null ? null : ['id' => $complaint->routingDepartment->id, 'name' => $complaint->routingDepartment->name],
            ],
            'handler' => $complaint->handler === null ? null : ['id' => $complaint->handler->id, 'name' => $complaint->handler->name],
            'due_at' => $complaint->due_at?->toIso8601String(),
            'is_overdue' => $complaint->isOverdue(),
            'escalated_at' => $complaint->escalated_at?->toIso8601String(),
            'history' => $complaint->relationLoaded('levelChanges') ? $complaint->levelChanges->map(fn (ComplaintLevelChange $change): array => [
                'from_level' => $change->from_level,
                'to_level' => $change->to_level,
                'from_channel' => $change->from_channel,
                'to_channel' => $change->to_channel,
                /** filed | raised | forwarded | escalated */
                'reason' => $change->reason,
                'occurred_at' => $change->occurred_at->toIso8601String(),
            ])->values()->all() : [],
        ];
    }

    /** @return array<string, mixed> */
    private function party(ComplaintParty $party, bool $forHandler): array
    {
        $data = $party->party_type === ComplaintPartyType::Employee
            ? ['type' => $party->party_type, 'id' => $party->employee_id, 'name' => $party->employee?->translatedName()]
            : ['type' => $party->party_type, 'id' => $party->department_id, 'name' => $party->department?->name];

        return $forHandler ? [...$data, 'forced_level' => $party->forced_level, 'forced_reason' => $party->forced_reason] : $data;
    }

    /** P-B02: the related complaint's id only for a viewer who may see that complaint (else even its existence leaks). */
    private function visibleRelatedId(Request $request, Complaint $complaint): ?string
    {
        $viewer = $request->user();
        $related = $complaint->related_complaint_id === null ? null : $complaint->relatedComplaint;

        return $viewer instanceof User && $related instanceof Complaint && app(ComplaintVisibility::class)->canSee($viewer, $related)
            ? $related->id
            : null;
    }
}
