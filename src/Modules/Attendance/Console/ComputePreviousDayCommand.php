<?php

declare(strict_types=1);

namespace Modules\Attendance\Console;

use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Modules\Attendance\Actions\ComputePreviousDayAttendance;

final class ComputePreviousDayCommand extends Command
{
    protected $signature = 'attendance:compute-previous-day';

    protected $description = "Compute yesterday's attendance for every employee and notify absences and incomplete days (once).";

    public function handle(ComputePreviousDayAttendance $action): int
    {
        $result = $action->handle(CarbonImmutable::today());
        $this->info("Days computed: {$result['computed']}, absences notified: {$result['absent']}, incomplete days notified: {$result['incomplete']}");

        return self::SUCCESS;
    }
}
