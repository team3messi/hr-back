<?php

declare(strict_types=1);

namespace Modules\Custody\Console;

use Illuminate\Console\Command;
use Modules\Custody\Actions\ProcessInventoryCounts;

/** Daily (K7): opens due inventory counts, reminds the counters, flags overdue counts. */
final class ProcessInventoryCountsCommand extends Command
{
    protected $signature = 'custody:process-counts';

    protected $description = 'Open due inventory counts of shared custody, send reminders and overdue alerts (K7).';

    public function handle(ProcessInventoryCounts $action): int
    {
        $result = $action->handle();
        $this->info("Opened {$result['opened']}, reminded {$result['reminded']}, overdue {$result['overdue']}.");

        return self::SUCCESS;
    }
}
