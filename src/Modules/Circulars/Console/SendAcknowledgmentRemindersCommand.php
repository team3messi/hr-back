<?php

declare(strict_types=1);

namespace Modules\Circulars\Console;

use Illuminate\Console\Command;
use Modules\Circulars\Actions\SendAcknowledgmentReminders;

final class SendAcknowledgmentRemindersCommand extends Command
{
    protected $signature = 'circulars:ack-reminders';

    protected $description = 'Remind recipients of mandatory circulars they have not acknowledged (every 2 working days).';

    public function handle(SendAcknowledgmentReminders $action): int
    {
        $this->info('Reminders sent: '.$action->handle());

        return self::SUCCESS;
    }
}
