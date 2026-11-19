<?php

declare(strict_types=1);

namespace Modules\DepartmentReports\Console;

use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Modules\DepartmentReports\Actions\EscalateLateDepartments;

final class EscalateCommand extends Command
{
    protected $signature = 'performance:escalate';

    protected $description = 'On the escalation day: flag late departments and alert Administration, once per cycle.';

    public function handle(EscalateLateDepartments $action): int
    {
        $this->info('Cycles escalated: '.json_encode($action->handle(CarbonImmutable::today())));

        return self::SUCCESS;
    }
}
