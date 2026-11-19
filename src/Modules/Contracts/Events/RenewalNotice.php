<?php

declare(strict_types=1);

namespace Modules\Contracts\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * A contract-renewal notification trigger. $kind: opened (→ HR + Administration), remind_hr, remind_administration,
 * decided (→ HR), informed (→ the employee).
 */
final readonly class RenewalNotice implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(public string $caseId, public string $kind) {}
}
