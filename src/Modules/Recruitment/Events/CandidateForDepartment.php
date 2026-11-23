<?php

declare(strict_types=1);

namespace Modules\Recruitment\Events;

use Illuminate\Foundation\Events\Dispatchable;

/** R9: a candidate is new for its hiring department (created, or moved there): its head is told. */
final readonly class CandidateForDepartment
{
    use Dispatchable;

    public function __construct(public string $candidateId) {}
}
