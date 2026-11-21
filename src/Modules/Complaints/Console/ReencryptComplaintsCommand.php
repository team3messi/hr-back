<?php

declare(strict_types=1);

namespace Modules\Complaints\Console;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Modules\Complaints\Actions\ReencryptComplaintData;

#[Signature('complaints:reencrypt')]
#[Description('H-22, one-off: re-encrypt complaint data from APP_KEY to the dedicated complaints key (idempotent, audited)')]
final class ReencryptComplaintsCommand extends Command
{
    public function handle(ReencryptComplaintData $action): int
    {
        $result = $action->handle();
        $this->info("Re-encrypted values: {$result['values']}, files: {$result['files']}; already on the dedicated key: {$result['skipped']}.");

        if ($result['unreadable'] > 0) {
            $this->error("Unreadable with either key: {$result['unreadable']} (left unchanged).");

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
