<?php

declare(strict_types=1);

namespace Modules\Attendance\Console;

use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Str;
use Modules\Attendance\Actions\RecalculateAttendance;
use Modules\Employees\Models\Employee;

final class RecalculateAttendanceCommand extends Command
{
    protected $signature = 'attendance:recalculate
        {--from= : First date (Y-m-d), default yesterday}
        {--to= : Last date (Y-m-d), default = from}
        {--employee= : Employee id or employee number (default: everyone)}';

    protected $description = 'Recalculate attendance days for a date range (HR / operations). Notifications are not re-sent.';

    public function handle(RecalculateAttendance $action): int
    {
        $from = $this->date('from') ?? CarbonImmutable::yesterday();
        $to = $this->date('to') ?? $from;

        if ($to->lt($from)) {
            $this->error('--to must be on or after --from.');

            return self::FAILURE;
        }

        $employeeIds = null;
        $employee = $this->option('employee');

        if (is_string($employee) && $employee !== '') {
            $id = Employee::query()->whereKey(Str::isUuid($employee) ? $employee : null)
                ->orWhere('employee_number', $employee)
                ->value('id');

            if (! is_string($id)) {
                $this->error("Unknown employee: {$employee}");

                return self::FAILURE;
            }

            $employeeIds = [$id];
        }

        $this->info('Days computed: '.$action->handle($employeeIds, $from, $to));

        return self::SUCCESS;
    }

    private function date(string $option): ?CarbonImmutable
    {
        $value = $this->option($option);

        return is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1 ? CarbonImmutable::parse($value) : null;
    }
}
