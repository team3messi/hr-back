<?php

declare(strict_types=1);

namespace Modules\Complaints\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Complaints\Enums\ViewerRole;
use Modules\Complaints\Models\Complaint;
use Modules\Complaints\Services\ComplaintAbilities;
use Modules\Identity\Models\User;

/**
 * A row of GET complaints. My own complaints show a role label for the handler; complaints I handle also show the
 * complainant (CP1) and the deadline.
 *
 * @mixin Complaint
 */
final class ComplaintListItemResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $user = $request->user();
        $mine = $user instanceof User && $user->employee_id !== null && $user->employee_id === $this->complainant_employee_id;

        $row = [
            'id' => $this->id,
            'number' => $this->number,
            /** complainant | handler */
            'viewer_role' => $mine ? 'complainant' : 'handler',
            'status' => $this->status,
            'level' => $this->level,
            /**
             * The handling channel, as text in the request language.
             *
             * @var string
             */
            'handled_by' => __('complaints.channels.'.$this->channel->value),
            'subject' => $this->subject,
            'submitted_at' => $this->submitted_at->toIso8601String(),
            'closed_at' => $this->closed_at?->toIso8601String(),
            /**
             * F3: the same flags as GET complaints/{id}.
             *
             * @var array{raise: bool, forward: bool, take: bool, assign: bool, close: bool, disclose: bool, messages: bool, attachments: bool, view_messages: bool, view_attachments: bool, view_access_log: bool}
             */
            'abilities' => ComplaintAbilities::for($this->resource, $mine ? ViewerRole::Complainant : ViewerRole::Handler),
        ];

        if ($mine) {
            return $row;
        }

        return [
            ...$row,
            'channel' => $this->channel,
            'complainant' => ['id' => $this->complainant->id, 'name' => $this->complainant->translatedName()],
            'handler' => $this->handler === null ? null : ['id' => $this->handler->id, 'name' => $this->handler->name],
            'due_at' => $this->due_at?->toIso8601String(),
            'is_overdue' => $this->isOverdue(),
        ];
    }
}
