<?php

declare(strict_types=1);

namespace Modules\Recruitment\Events;

use Illuminate\Foundation\Events\Dispatchable;

/** R9: an interview was scheduled (or rescheduled): the hiring head is told. */
final readonly class InterviewScheduled
{
    use Dispatchable;

    public function __construct(public string $candidateId) {}
}
