<?php

declare(strict_types=1);

namespace Modules\Leave\Events;

/** V53: HR approved or rejected a year-end payout (dispatched after commit; the employee is notified). */
final readonly class YearEndPayoutDecided
{
    public function __construct(public string $choiceId) {}
}
