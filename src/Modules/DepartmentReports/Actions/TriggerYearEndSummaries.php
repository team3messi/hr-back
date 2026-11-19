<?php

declare(strict_types=1);

namespace Modules\DepartmentReports\Actions;

use Carbon\CarbonImmutable;
use Modules\Performance\Actions\GenerateYearEndSummaries;
use Modules\Performance\Models\PerformanceCycle;

/**
 * performance:year-end-summary (daily): once last year's December cycle is open, asks Performance to (re)generate
 * last year's summaries. Performance decides the freeze itself (December complete, or 31 January at the latest) and
 * returns 0 once frozen (M6).
 */
final readonly class TriggerYearEndSummaries
{
    public function __construct(private GenerateYearEndSummaries $summaries) {}

    /** @return int|null rows written, or null when not due yet */
    public function handle(CarbonImmutable $today): ?int
    {
        $year = $today->year - 1;
        $december = PerformanceCycle::query()->where('year', $year)->where('month', 12)->first();

        if (! $december instanceof PerformanceCycle || $december->opened_at === null) {
            return null;
        }

        return $this->summaries->handle($year);
    }
}
