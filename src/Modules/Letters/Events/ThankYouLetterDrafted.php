<?php

declare(strict_types=1);

namespace Modules\Letters\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/** A thank-you letter was drafted and waits for its approval (G3, V10); ids only. */
final readonly class ThankYouLetterDrafted implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(public string $letterId, public string $drafterUserId) {}
}
