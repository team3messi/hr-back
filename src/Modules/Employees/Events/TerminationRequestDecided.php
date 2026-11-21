<?php

declare(strict_types=1);

namespace Modules\Employees\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/** V19: a protected employee's termination request was submitted / decided (ids only). */
final readonly class TerminationRequestDecided implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(public string $requestId) {}
}
