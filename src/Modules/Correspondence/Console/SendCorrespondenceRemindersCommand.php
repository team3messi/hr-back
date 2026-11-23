<?php

declare(strict_types=1);

namespace Modules\Correspondence\Console;

use Illuminate\Console\Command;
use Modules\Correspondence\Actions\SendCorrespondenceReminders;

final class SendCorrespondenceRemindersCommand extends Command
{
    protected $signature = 'correspondence:remind';

    protected $description = 'Remind assignees of letters due on the next working day and tell HR of overdue letters (daily).';

    public function handle(SendCorrespondenceReminders $action): int
    {
        $this->info('Letters notified: '.$action->handle());

        return self::SUCCESS;
    }
}
