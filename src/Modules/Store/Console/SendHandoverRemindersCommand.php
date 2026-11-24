<?php

declare(strict_types=1);

namespace Modules\Store\Console;

use Illuminate\Console\Command;
use Modules\Store\Actions\SendHandoverAcknowledgmentReminders;

final class SendHandoverRemindersCommand extends Command
{
    protected $signature = 'store:handover-reminders';

    protected $description = 'Remind receivers of handovers not acknowledged after 2 days (daily; at most one reminder a day per handover).';

    public function handle(SendHandoverAcknowledgmentReminders $action): int
    {
        $this->info('Handovers due: '.$action->handle());

        return self::SUCCESS;
    }
}
