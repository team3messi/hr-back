<?php

declare(strict_types=1);

namespace Modules\DepartmentReports\Console;

use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Modules\DepartmentReports\Actions\OpenPerformanceCycle;

final class OpenCycleCommand extends Command
{
    protected $signature = 'performance:open-cycle';

    protected $description = "Open last month's cycle (evaluation forms, department cycles, compiled reports), once.";

    public function handle(OpenPerformanceCycle $action): int
    {
        $this->info('Opened: '.json_encode($action->handle(CarbonImmutable::today())));

        return self::SUCCESS;
    }
}
