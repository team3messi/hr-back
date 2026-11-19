<?php

declare(strict_types=1);

namespace Modules\Complaints\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/** A message was posted on a complaint (ids only, never content). Worker 4. */
final readonly class ComplaintMessagePosted implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(public string $complaintId, public string $messageId) {}
}
