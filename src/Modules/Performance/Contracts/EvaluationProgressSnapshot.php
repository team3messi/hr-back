<?php

declare(strict_types=1);

namespace Modules\Performance\Contracts;

/** Counts of evaluation forms: done = submitted + acknowledged + excluded. */
final readonly class EvaluationProgressSnapshot
{
    public function __construct(
        public int $total,
        /** Submitted or acknowledged. */
        public int $submitted,
        public int $excluded,
    ) {}

    public function done(): int
    {
        return $this->submitted + $this->excluded;
    }

    public function remaining(): int
    {
        return max(0, $this->total - $this->done());
    }

    /** True when every form is done (also true for zero forms). */
    public function isComplete(): bool
    {
        return $this->remaining() === 0;
    }
}
