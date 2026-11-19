<?php

declare(strict_types=1);

namespace Modules\Letters\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/** The CEO issued a thank-you letter (ids only). */
final readonly class ThankYouLetterIssued implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(public string $letterId) {}
}
