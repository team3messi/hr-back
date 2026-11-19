<?php

declare(strict_types=1);

namespace Modules\Requests\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;
use Modules\Requests\Enums\FaultStatus;

/** A fault report moved to a new status (dispatched after the transaction commits). */
final readonly class FaultReportStatusChanged implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(
        public string $faultReportId,
        public FaultStatus $from,
        public FaultStatus $to,
        public ?string $changedByUserId,
    ) {}
}
