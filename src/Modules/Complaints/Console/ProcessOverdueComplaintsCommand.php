<?php

declare(strict_types=1);

namespace Modules\Complaints\Console;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Modules\Complaints\Actions\ProcessOverdueComplaints;

#[Signature('complaints:process-overdue')]
#[Description('Escalate overdue normal/confidential complaints to the Admin & HR director; remind very confidential / CEO-accused handlers')]
final class ProcessOverdueComplaintsCommand extends Command
{
    public function handle(ProcessOverdueComplaints $action): int
    {
        $result = $action->handle();
        $this->info("Escalated: {$result['escalated']}, reminded: {$result['reminded']}.");

        if ($result['failed'] > 0) {
            $this->error("Failed: {$result['failed']} (reported).");

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
