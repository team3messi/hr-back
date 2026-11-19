<?php

declare(strict_types=1);

namespace Modules\Leave\Console;

use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Modules\Leave\Actions\RunCarryOver;

final class CarryOverCommand extends Command
{
    protected $signature = 'leave:carry-over {--year= : Year to close (default: the previous year)}';

    protected $description = 'Carry unused leave into the next year and forfeit the rest (re-runnable: posts corrections).';

    public function handle(RunCarryOver $action): int
    {
        $option = $this->option('year');
        $year = is_string($option) && ctype_digit($option) ? (int) $option : CarbonImmutable::today()->year - 1;

        if ($year >= CarbonImmutable::today()->year) {
            $this->error("Year {$year} is not over yet.");

            return self::FAILURE;
        }

        $this->info("Carry-over entries posted for {$year}: ".$action->handle($year));

        return self::SUCCESS;
    }
}
