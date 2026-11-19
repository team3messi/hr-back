<?php

declare(strict_types=1);

namespace Modules\Complaints\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/** A complaint passed its deadline (after commit): N / CF escalated to the director, VC / OW reminded. Carries the id only; listeners use ComplaintVisibility::recipients() and stay content-free. */
final readonly class ComplaintOverdue implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    /** @param  string|null  $actorUserId  who caused it (not notified about their own action); null = the system */
    public function __construct(public string $complaintId, public ?string $actorUserId = null) {}
}
