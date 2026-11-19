<?php

declare(strict_types=1);

namespace Modules\Requests\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/** A new fault report was submitted (dispatched after the transaction commits). */
final readonly class FaultReportSubmitted implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(public string $faultReportId) {}
}
