<?php

declare(strict_types=1);

namespace Modules\Identity\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/** H-01: a reset for an account without an email waits for the CEO / Deputy CEO (ids only). */
final readonly class PasswordResetRequested implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(public string $requestId) {}
}
