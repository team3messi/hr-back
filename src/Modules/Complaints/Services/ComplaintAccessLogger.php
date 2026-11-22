<?php

declare(strict_types=1);

namespace Modules\Complaints\Services;

use Illuminate\Http\Request;
use Modules\Complaints\Enums\ComplaintAccessAction;
use Modules\Complaints\Enums\ComplaintChannel;
use Modules\Complaints\Enums\ViewerRole;
use Modules\Complaints\Models\Complaint;
use Modules\Complaints\Models\ComplaintAccessLog;
use Modules\Complaints\Models\ComplaintDelegation;
use Modules\Identity\Enums\Role;
use Modules\Identity\Models\User;

/**
 * Writes complaint_access_logs (§13.2-7): every authorized read or action, metadata only (never content).
 * Complaints NEVER use AuditLogger / audit_logs, which HR and system_admin can read.
 *
 * `meta.as` records the actor's standing on the complaint AT THAT MOMENT (owner decision #2, Phase 9): handler (an
 * assigned / current handler of its channel), delegate (a CEO complaint delegate), complainant, disclosed. The Deputy
 * CEO's oversight shows `assigned_handler` (no identity) for `handler` rows and the full name for everyone else, so the
 * answer stays right historically. Callers that change the complaint before logging pass `as` themselves (asOf()).
 */
final readonly class ComplaintAccessLogger
{
    public function __construct(
        private Request $request,
        private ComplaintVisibilityService $visibility,
    ) {}

    /** The actor's standing to store in meta.as; call BEFORE an action that takes the actor's access away. */
    public function asOf(User $user, Complaint $complaint): string
    {
        $role = $this->visibility->viewerRole($user, $complaint);

        if ($role === ViewerRole::Handler && $complaint->channel === ComplaintChannel::Ceo && ! $user->hasRole(Role::Ceo->value)) {
            return 'delegate';
        }

        return $role->value;
    }

    /** G-19: a CEO complaint delegation granted / revoked, in the complaint access log (never audit_logs, never the reason). */
    public function recordDelegation(ComplaintDelegation $delegation, User $actor, ComplaintAccessAction $action): ComplaintAccessLog
    {
        return ComplaintAccessLog::query()->create([
            'complaint_id' => null,
            'user_id' => $actor->id,
            'action' => $action,
            'meta' => [
                'delegation_id' => $delegation->id,
                'delegate_user_id' => $delegation->delegate_user_id,
                'starts_on' => $delegation->starts_on->toDateString(),
                'ends_on' => $delegation->ends_on->toDateString(),
            ],
            'ip_address' => $this->request->ip(),
            'user_agent' => $this->request->userAgent(),
            'occurred_at' => now(),
        ]);
    }

    /** @param  array<string, scalar|null|list<string>>  $meta  ids / labels only, never content */
    public function record(Complaint $complaint, ?User $user, ComplaintAccessAction $action, array $meta = []): ComplaintAccessLog
    {
        if ($user !== null && ! isset($meta['as'])) {
            $meta['as'] = $this->asOf($user, $complaint);
        }

        return ComplaintAccessLog::query()->create([
            'complaint_id' => $complaint->id,
            'user_id' => $user?->id,
            'action' => $action,
            'meta' => $meta === [] ? null : $meta,
            'ip_address' => $this->request->ip(),
            'user_agent' => $this->request->userAgent(),
            'occurred_at' => now(),
        ]);
    }
}
