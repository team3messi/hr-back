<?php

declare(strict_types=1);

namespace Modules\DepartmentReports\Console;

use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Modules\DepartmentReports\Actions\TriggerYearEndSummaries;

final class YearEndSummaryCommand extends Command
{
    protected $signature = 'performance:year-end-summary';

    protected $description = "After December's escalation day: (re)generate last year's evaluation summaries.";

    public function handle(TriggerYearEndSummaries $action): int
    {
        $this->info('Summaries: '.json_encode($action->handle(CarbonImmutable::today())));

        return self::SUCCESS;
    }
}
