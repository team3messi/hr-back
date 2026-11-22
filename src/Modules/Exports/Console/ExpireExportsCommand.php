<?php

declare(strict_types=1);

namespace Modules\Exports\Console;

use Illuminate\Console\Command;
use Modules\Exports\Actions\ExpireExports;

final class ExpireExportsCommand extends Command
{
    protected $signature = 'exports:expire';

    protected $description = 'Delete export files older than 24 hours (the export rows are kept as expired).';

    public function handle(ExpireExports $action): int
    {
        $this->info("Expired {$action->handle()} export(s).");

        return self::SUCCESS;
    }
}
