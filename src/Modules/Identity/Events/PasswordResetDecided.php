<?php

declare(strict_types=1);

namespace Modules\Identity\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/** H-01: a reset request was approved or rejected (ids only; the password is never in an event). */
final readonly class PasswordResetDecided implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(public string $requestId) {}
}
