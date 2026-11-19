<?php

declare(strict_types=1);

namespace Modules\Attendance\Console;

use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Modules\Attendance\Actions\FinalizeAttendanceDays;

final class FinalizeAttendanceDaysCommand extends Command
{
    protected $signature = 'attendance:finalize-days';

    /** @var list<string> the former nightly name keeps working */
    protected $aliases = ['attendance:compute-previous-day'];

    protected $description = 'Finalize the last days whose punch window has closed and notify absences and incomplete days (once). Run hourly.';

    public function handle(FinalizeAttendanceDays $action): int
    {
        $result = $action->handle(CarbonImmutable::today());
        $this->info("Days computed: {$result['computed']}, absences notified: {$result['absent']}, incomplete days notified: {$result['incomplete']}");

        return self::SUCCESS;
    }
}
