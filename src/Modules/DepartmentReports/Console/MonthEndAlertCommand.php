<?php

declare(strict_types=1);

namespace Modules\DepartmentReports\Console;

use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Modules\DepartmentReports\Actions\SendMonthEndAlert;

final class MonthEndAlertCommand extends Command
{
    protected $signature = 'performance:month-end-alert';

    protected $description = 'On the last working day of the month (from the alert time): one combined evaluation + report alert per manager, once.';

    public function handle(SendMonthEndAlert $action): int
    {
        $this->info('Managers alerted: '.json_encode($action->handle(CarbonImmutable::now())));

        return self::SUCCESS;
    }
}
