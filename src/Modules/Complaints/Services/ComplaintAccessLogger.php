<?php

declare(strict_types=1);

namespace Modules\Complaints\Services;

use Illuminate\Http\Request;
use Modules\Complaints\Enums\ComplaintAccessAction;
use Modules\Complaints\Models\Complaint;
use Modules\Complaints\Models\ComplaintAccessLog;
use Modules\Identity\Models\User;

/**
 * Writes complaint_access_logs (§13.2-7): every authorized read or action, metadata only (never content).
 * Complaints NEVER use AuditLogger / audit_logs, which administration and system_admin can read.
 */
final readonly class ComplaintAccessLogger
{
    public function __construct(private Request $request) {}

    /** @param  array<string, scalar|null|list<string>>  $meta  ids / labels only, never content */
    public function record(Complaint $complaint, ?User $user, ComplaintAccessAction $action, array $meta = []): ComplaintAccessLog
    {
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
