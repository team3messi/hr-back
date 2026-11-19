<?php

declare(strict_types=1);

namespace Modules\Contracts\Console;

use Illuminate\Console\Command;
use Modules\Contracts\Actions\ProcessContractRenewals;

final class ProcessContractRenewalsCommand extends Command
{
    protected $signature = 'contracts:renewal-alerts';

    protected $description = 'Open renewal cases 30 days before contracts end and remind HR / Administration.';

    public function handle(ProcessContractRenewals $action): int
    {
        $result = $action->handle();
        $this->info("Opened {$result['opened']}, cancelled {$result['cancelled']}, reminded {$result['reminded']}.");

        return self::SUCCESS;
    }
}
