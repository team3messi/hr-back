<?php

declare(strict_types=1);

namespace Modules\Leave\Console;

use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Modules\Leave\Actions\CompleteFinishedLeave;

final class CompleteLeaveCommand extends Command
{
    protected $signature = 'leave:complete';

    protected $description = 'Mark approved leave whose last day has passed as completed.';

    public function handle(CompleteFinishedLeave $action): int
    {
        $this->info('Requests completed: '.$action->handle(CarbonImmutable::today()));

        return self::SUCCESS;
    }
}
