<?php

declare(strict_types=1);

namespace Modules\Identity\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Identity\Enums\PasswordResetRequestStatus;
use Modules\Identity\Models\PasswordResetRequest;
use Modules\Identity\Models\User;
use Modules\Identity\Services\PasswordResetApproval;
use Modules\Identity\Services\RoleGrantGuard;
use Modules\Shared\Http\Resources\LoadsSummaries;
use Modules\Shared\Support\Summaries;

/** @mixin PasswordResetRequest */
final class PasswordResetRequestResource extends JsonResource
{
    use LoadsSummaries;

    /** @return list<string> */
    protected static function summaryRelations(): array
    {
        return ['decidedBy.employee'];
    }

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $this->loadSummaries();

        /** @var PasswordResetRequest $reset */
        $reset = $this->resource;
        $viewer = $request->user();
        $open = $viewer instanceof User && $reset->status === PasswordResetRequestStatus::Pending
            && PasswordResetApproval::maySee($viewer, $reset);
        $decider = $open && PasswordResetApproval::mayDecide($viewer, $reset);
        // H-29 at approval time: a target that became sensitive is refused (422), so the approve flag is false.
        $sensitive = RoleGrantGuard::protectedChanges([], array_values(array_filter($reset->user->getRoleNames()->all(), is_string(...))))['added'] !== [];

        return [
            'id' => $reset->id,
            /**
             * F3: what the viewer may do now (same rules as the endpoints).
             *
             * @var array{approve: bool, reject: bool, cancel: bool}
             */
            'abilities' => [
                'approve' => $decider && ! $sensitive,
                'reject' => $decider,
                'cancel' => $open && $reset->requested_by_user_id === $viewer->id,
            ],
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
            /** Summary (display fields only; null when you may not open it). */
            'decided_by' => Summaries::user($this->resource->decidedBy, self::viewerOf($request)),
            'decided_at' => $reset->decided_at?->toIso8601String(),
            'decision_note' => $reset->decision_note,
            'created_at' => $reset->created_at?->toIso8601String(),
        ];
    }
}
