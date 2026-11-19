<?php

declare(strict_types=1);

namespace Modules\Attendance\Services\Calculation;

use Illuminate\Support\Str;
use Modules\Attendance\Contracts\MonthlyTotals;
use Modules\Attendance\Events\LatenessThresholdExceeded;
use Modules\Attendance\Models\AttendanceLatenessWarning;
use Modules\Employees\Models\Employee;
use Modules\Shared\Services\Settings;

/**
 * T3: once an employee's monthly late + early-leave minutes first exceed the threshold (setting
 * attendance_lateness_warning_minutes, default 60), a warning row is inserted (unique per employee and month,
 * so it is sent once) and LatenessThresholdExceeded is dispatched after commit. A later drop below the threshold
 * (e.g. hourly leave approved) does not undo a sent warning.
 */
final readonly class LatenessWarnings
{
    public function __construct(
        private MonthlyTotals $totals,
        private Settings $settings,
    ) {}

    /** Returns true when a warning was sent now. */
    public function check(Employee $employee, int $year, int $month): bool
    {
        $minutes = $this->totals->forEmployee($employee, $year, $month)->latenessMinutes();
        $threshold = $this->settings->get('attendance_lateness_warning_minutes');
        $threshold = is_int($threshold) ? $threshold : 60;

        if ($minutes <= $threshold) {
            return false;
        }

        $inserted = AttendanceLatenessWarning::query()->toBase()->insertOrIgnore([
            'id' => (string) Str::uuid7(),
            'employee_id' => $employee->id,
            'year' => $year,
            'month' => $month,
            'minutes_at_warning' => $minutes,
            'sent_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        if ($inserted === 0) {
            return false;
        }

        LatenessThresholdExceeded::dispatch($employee->id, $year, $month, $minutes);

        return true;
    }
}
