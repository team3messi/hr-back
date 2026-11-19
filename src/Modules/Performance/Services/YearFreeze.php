<?php

declare(strict_types=1);

namespace Modules\Performance\Services;

use Carbon\CarbonImmutable;
use Modules\DepartmentReports\Models\DepartmentCycle;
use Modules\Performance\Models\PerformanceCycle;

/**
 * Owner decision (M6): a year's evaluations freeze when December's cycle is complete (every department of it
 * complete), and at the latest on 31 January of the next year. Once frozen, the year-end summaries are locked and no
 * form of that year can be reopened.
 */
final class YearFreeze
{
    public function isFrozen(int $year): bool
    {
        if (CarbonImmutable::today()->greaterThanOrEqualTo(self::fallback($year))) {
            return true;
        }

        $december = PerformanceCycle::query()->where('year', $year)->where('month', 12)->value('id');

        if (! is_string($december)) {
            return false;
        }

        $departments = DepartmentCycle::query()->where('cycle_id', $december);

        return $departments->exists() && ! (clone $departments)->whereNull('completed_at')->exists();
    }

    public static function fallback(int $year): CarbonImmutable
    {
        return CarbonImmutable::create($year + 1, 1, 31)?->startOfDay() ?? throw new \LogicException('Invalid year.');
    }
}
