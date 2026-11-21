<?php

declare(strict_types=1);

namespace Modules\DepartmentReports\Console;

use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Modules\DepartmentReports\Actions\SendCycleReminders;

final class RemindCommand extends Command
{
    protected $signature = 'performance:remind';

    protected $description = 'Working days, from the reminder time: remind incomplete departments (daily) and unacknowledged evaluations (once).';

    public function handle(SendCycleReminders $action): int
    {
        $this->info('Reminders: '.json_encode($action->handle(CarbonImmutable::now())));

        return self::SUCCESS;
    }
}
