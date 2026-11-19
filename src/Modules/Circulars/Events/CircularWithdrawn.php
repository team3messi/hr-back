<?php

declare(strict_types=1);

namespace Modules\Circulars\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

final readonly class CircularWithdrawn implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(public string $circularId) {}
}
