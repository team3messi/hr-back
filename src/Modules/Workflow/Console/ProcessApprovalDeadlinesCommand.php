<?php

declare(strict_types=1);

namespace Modules\Workflow\Console;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Modules\Workflow\Actions\ProcessApprovalDeadlines;

#[Signature('workflow:process-deadlines')]
#[Description('Send due approval reminders and escalate overdue department-manager steps')]
final class ProcessApprovalDeadlinesCommand extends Command
{
    public function handle(ProcessApprovalDeadlines $action): int
    {
        $result = $action->handle();

        $this->info("Reminded: {$result['reminded']}, escalated: {$result['escalated']}.");

        if ($result['failed'] > 0) {
            $this->error("Failed: {$result['failed']} (reported).");

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
