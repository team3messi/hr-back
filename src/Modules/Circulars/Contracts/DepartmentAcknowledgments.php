<?php

declare(strict_types=1);

namespace Modules\Circulars\Contracts;

/** One department's circular acknowledgments for one month (see AcknowledgmentStats). */
final readonly class DepartmentAcknowledgments
{
    public function __construct(
        public string $departmentId,
        public int $year,
        public int $month,
        /** Circulars requiring acknowledgment that reached at least one employee of the department. */
        public int $circulars,
        /** Recipient rows (circular × employee of the department). */
        public int $sent,
        /** Of those, acknowledged (at any time up to now). */
        public int $acknowledged,
        /** sent − acknowledged. */
        public int $pending,
    ) {}
}
