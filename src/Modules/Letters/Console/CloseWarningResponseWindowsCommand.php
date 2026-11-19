<?php

declare(strict_types=1);

namespace Modules\Letters\Console;

use Illuminate\Console\Command;
use Modules\Letters\Actions\Warnings\CloseWarningResponseWindows;

final class CloseWarningResponseWindowsCommand extends Command
{
    protected $signature = 'warnings:response-deadlines';

    protected $description = 'Move warning cases whose 3-working-day response window ended to "awaiting proposal" and notify HR.';

    public function handle(CloseWarningResponseWindows $action): int
    {
        $this->info('Cases moved to awaiting proposal: '.$action->handle());

        return self::SUCCESS;
    }
}
