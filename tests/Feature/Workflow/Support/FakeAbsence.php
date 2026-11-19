<?php

declare(strict_types=1);

namespace Tests\Feature\Workflow\Support;

use Carbon\CarbonInterface;
use Modules\Employees\Models\Employee;
use Modules\Workflow\Contracts\AbsenceChecker;

/** AbsenceChecker for tests: the listed employees are absent on every date. */
final class FakeAbsence implements AbsenceChecker
{
    /** @var list<string> */
    public array $absent = [];

    public function isAbsentOn(Employee $employee, CarbonInterface $date): bool
    {
        return in_array($employee->id, $this->absent, true);
    }

    public static function install(): self
    {
        $fake = new self;
        app()->instance(AbsenceChecker::class, $fake);

        return $fake;
    }
}
