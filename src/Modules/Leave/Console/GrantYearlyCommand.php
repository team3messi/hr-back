<?php

declare(strict_types=1);

namespace Modules\Leave\Console;

use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Modules\Leave\Actions\RunYearlyGrant;

final class GrantYearlyCommand extends Command
{
    protected $signature = 'leave:grant-yearly';

    protected $description = "Post the current year's leave grants (sick), including new hires (idempotent).";

    public function handle(RunYearlyGrant $action): int
    {
        $this->info('Grants posted: '.$action->handle(CarbonImmutable::today()));

        return self::SUCCESS;
    }
}
