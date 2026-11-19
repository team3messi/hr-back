<?php

declare(strict_types=1);

namespace Modules\Leave\Console;

use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Modules\Leave\Actions\RunMonthlyAccrual;

final class AccrueMonthlyCommand extends Command
{
    protected $signature = 'leave:accrue-monthly';

    protected $description = 'Post due monthly leave accruals (idempotent; catches up missed months).';

    public function handle(RunMonthlyAccrual $action): int
    {
        $this->info('Accrual entries posted: '.$action->handle(CarbonImmutable::today()));

        return self::SUCCESS;
    }
}
