<?php

declare(strict_types=1);

namespace Modules\Workflow\Console;

use Illuminate\Console\Command;
use Modules\Workflow\Actions\RerouteStepsForV29;

final class RerouteStepsForV29Command extends Command
{
    protected $signature = 'workflow:reroute-v29';

    protected $description = 'Once on deploy (V29): re-route open approval steps held by the CEO, the Deputy CEO or an out-of-department manager.';

    public function handle(RerouteStepsForV29 $action): int
    {
        $counts = $action->handle();
        $this->info("Rerouted: {$counts['rerouted']}, failed: {$counts['failed']}.");

        return self::SUCCESS;
    }
}
