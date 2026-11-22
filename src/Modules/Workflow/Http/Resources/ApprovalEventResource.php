<?php

declare(strict_types=1);

namespace Modules\Workflow\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Workflow\Models\ApprovalEvent;

/**
 * One entry of the request timeline.
 *
 * @mixin ApprovalEvent
 */
final class ApprovalEventResource extends JsonResource
{
    private bool $maskNote = false;

    private ?string $noteAuthorId = null;

    /** P-B09: show the note only when this user wrote it (never when null). */
    public function noteOnlyBy(?string $userId): self
    {
        $this->maskNote = true;
        $this->noteAuthorId = $userId;

        return $this;
    }

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            /** submitted | submitted_on_behalf | assigned | rerouted | reminded | escalated | approved | rejected | skipped | cancelled | ... */
            'type' => $this->type,
            'step_id' => $this->approval_instance_step_id,
            /** Null = done by the system (scheduler). */
            'actor' => $this->whenLoaded('actor', fn () => $this->actor === null ? null : ['id' => $this->actor->id, 'name' => $this->actor->name]),
            'on_behalf_of_employee_id' => $this->on_behalf_of_employee_id,
            'from_employee_id' => $this->from_employee_id,
            'to_employee_id' => $this->to_employee_id,
            'note' => $this->maskNote && ($this->noteAuthorId === null || $this->actor_user_id !== $this->noteAuthorId) ? null : $this->note,
            /** @var array<string, string|int|float|bool|null|list<string|int|float|bool|null>>|null */
            'meta' => $this->meta,
            'occurred_at' => $this->occurred_at->toIso8601String(),
        ];
    }
}
