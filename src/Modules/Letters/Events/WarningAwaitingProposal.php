<?php

declare(strict_types=1);

namespace Modules\Letters\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/** A warning case moved (ids only; see SendLetterNotifications for who is told). */
final readonly class WarningAwaitingProposal implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(public string $warningId) {}
}
