<?php

declare(strict_types=1);

namespace Modules\Letters\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/** HR dismissed a manager's recommendation (ids only): the recommending manager is told; the employee never. */
final readonly class WarningDismissed implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(public string $warningId) {}
}
