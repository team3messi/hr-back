<?php

declare(strict_types=1);

namespace Modules\Workflow\Actions;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Identity\Models\User;
use Modules\Shared\Enums\AuditAction;
use Modules\Shared\Services\AuditLogger;
use Modules\Workflow\Events\DelegationRevoked;
use Modules\Workflow\Models\Delegation;

/** Ends a delegation now. Not possible once it is revoked or its last day has passed. */
final readonly class RevokeDelegation
{
    public function __construct(private AuditLogger $audit) {}

    /** $actor null = the system (Q-CL2: the delegator was terminated). */
    public function handle(Delegation $delegation, ?User $actor, ?string $reason = null): Delegation
    {
        return DB::transaction(function () use ($delegation, $actor, $reason): Delegation {
            $delegation = Delegation::query()->whereKey($delegation->id)->lockForUpdate()->firstOrFail();

            if ($delegation->revoked_at !== null || $delegation->ends_on->toDateString() < now()->toDateString()) {
                throw ValidationException::withMessages(['delegation' => __('workflow.delegation_not_revocable')]);
            }

            $delegation->forceFill(['revoked_at' => now(), 'revoked_by_user_id' => $actor?->id])->save();

            $this->audit->record(AuditAction::DelegationRevoked, $delegation, meta: [
                'delegator_employee_id' => $delegation->delegator_employee_id,
                'delegate_employee_id' => $delegation->delegate_employee_id,
                'reason' => $reason,
            ], actorUserId: $actor?->id);
            DelegationRevoked::dispatch($delegation->id, $actor?->id);

            return $delegation->load(['delegator', 'delegate', 'createdBy', 'revokedBy']);
        });
    }
}
