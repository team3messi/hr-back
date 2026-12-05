<?php

declare(strict_types=1);

namespace Modules\Leave\Console;

use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Event;
use Modules\Employees\Enums\EmployeeStatus;
use Modules\Employees\Models\Employee;
use Modules\Leave\Events\YearEndChoiceDue;
use Modules\Leave\Models\LeaveYearEndChoice;
use Modules\Leave\Services\EntitlementResolver;
use Modules\Leave\Services\YearEndChoices;

/**
 * V53: reminds active employees eligible for annual leave to choose carry-over or payout. Scheduled on
 * 1 December (everyone) and 24 December (`--final`: only those who have not chosen). December only.
 */
final class YearEndReminderCommand extends Command
{
    protected $signature = 'leave:year-end-reminder {--final : Only employees who have not chosen yet}';

    protected $description = 'Remind employees to choose carry-over or payout for this year\'s remaining annual leave.';

    public function handle(YearEndChoices $choices, EntitlementResolver $entitlements): int
    {
        $today = CarbonImmutable::today();

        if (! $choices->isOpen($today->year, $today)) {
            $this->error('The year-end choice is open in December only.');

            return self::FAILURE;
        }

        $final = (bool) $this->option('final');
        $types = $choices->types();
        $ids = [];

        Employee::query()->where('status', EmployeeStatus::Active)->orderBy('id')
            ->chunkById(200, function ($employees) use ($types, $entitlements, $today, $final, &$ids): void {
                foreach ($employees as $employee) {
                    foreach ($types as $type) {
                        if (! $entitlements->isEligible($employee, $type, $today)) {
                            continue;
                        }

                        $chosen = $final && LeaveYearEndChoice::query()->where('employee_id', $employee->id)
                            ->where('leave_type_id', $type->id)->where('year', $today->year)->exists();

                        if (! $chosen) {
                            $ids[$employee->id] = true;
                        }
                    }
                }
            });

        if ($ids !== []) {
            Event::dispatch(new YearEndChoiceDue(array_keys($ids), $today->year, $final));
        }

        $this->info('Reminded: '.count($ids));

        return self::SUCCESS;
    }
}
