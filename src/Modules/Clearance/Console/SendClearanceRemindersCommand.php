<?php

declare(strict_types=1);

namespace Modules\Clearance\Console;

use Illuminate\Console\Command;
use Modules\Clearance\Actions\SendClearanceReminders;

final class SendClearanceRemindersCommand extends Command
{
    protected $signature = 'clearance:remind';

    protected $description = 'Remind HR of incomplete clearances every N working days (setting clearance_reminder_working_days).';

    public function handle(SendClearanceReminders $action): int
    {
        $this->info('Clearance reminders sent: '.$action->handle());

        return self::SUCCESS;
    }
}
