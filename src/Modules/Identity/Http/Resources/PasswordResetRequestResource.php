<?php

declare(strict_types=1);

namespace Modules\Identity\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Identity\Models\PasswordResetRequest;

/** @mixin PasswordResetRequest */
final class PasswordResetRequestResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        /** @var PasswordResetRequest $reset */
        $reset = $this->resource;

        return [
            'id' => $reset->id,
            'user' => ['id' => $reset->user->id, 'name' => $reset->user->name],
            'requested_by' => ['id' => $reset->requestedBy->id, 'name' => $reset->requestedBy->name],
            /** reset | first_email (G-44) */
            'kind' => $reset->kind->value,
            /** first_email: the requested address (not live until approved AND confirmed) */
            'email' => $reset->email,
            'reason' => $reset->reason,
            /** pending | approved | rejected | cancelled */
            'status' => $reset->status->value,
            'decided_by_user_id' => $reset->decided_by_user_id,
            'decided_at' => $reset->decided_at?->toIso8601String(),
            'decision_note' => $reset->decision_note,
            'created_at' => $reset->created_at?->toIso8601String(),
        ];
    }
}
