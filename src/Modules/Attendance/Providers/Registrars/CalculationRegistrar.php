<?php

declare(strict_types=1);

namespace Modules\Attendance\Providers\Registrars;

use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Facades\Event;
use Modules\Attendance\Console\FinalizeAttendanceDaysCommand;
use Modules\Attendance\Console\RecalculateAttendanceCommand;
use Modules\Attendance\Contracts\MonthlyTotals;
use Modules\Attendance\Events\PunchesRecorded;
use Modules\Attendance\Services\Calculation\AttendanceMonthlyTotals;
use Modules\Attendance\Services\Calculation\CalculationTriggers;
use Modules\Calendar\Models\Holiday;
use Modules\Calendar\Models\ScheduleAssignment;
use Modules\Calendar\Models\ScheduleOverride;
use Modules\Calendar\Models\WorkScheduleDay;
use Modules\Calendar\Models\WorkScheduleVersion;
use Modules\Employees\Models\Employee;
use Modules\Leave\Events\LeaveCancelled;
use Modules\Leave\Events\LeaveRecorded;
use Modules\Leave\Events\LeaveRefunded;
use Modules\Leave\Events\LeaveShortened;
use Modules\Organization\Models\Department;
use Modules\Shared\Events\SettingChanged;
use Modules\Workflow\Events\InstanceApproved;
use Modules\Workflow\Events\InstanceCancelled;

/** Worker 2 (calculation): the monthly totals binding, the attendance commands and the T9 recalculation triggers. */
final class CalculationRegistrar implements Registrar
{
    public function register(Application $app): void
    {
        $app->bind(MonthlyTotals::class, AttendanceMonthlyTotals::class);
    }

    public function boot(Application $app): void
    {
        if ($app->runningInConsole() && $app instanceof \Illuminate\Foundation\Application) {
            \Illuminate\Console\Application::starting(function ($artisan): void {
                $artisan->resolveCommands([FinalizeAttendanceDaysCommand::class, RecalculateAttendanceCommand::class]);
            });
        }

        Event::listen(PunchesRecorded::class, [CalculationTriggers::class, 'punchesRecorded']);
        Event::listen(InstanceApproved::class, [CalculationTriggers::class, 'instanceApproved']);
        Event::listen(InstanceCancelled::class, [CalculationTriggers::class, 'instanceCancelled']);
        Event::listen(LeaveRecorded::class, [CalculationTriggers::class, 'leaveRecorded']);
        Event::listen(LeaveCancelled::class, [CalculationTriggers::class, 'leaveCancelled']);
        Event::listen(LeaveRefunded::class, [CalculationTriggers::class, 'leaveRefunded']);
        Event::listen(LeaveShortened::class, [CalculationTriggers::class, 'leaveShortened']);
        Event::listen(SettingChanged::class, [CalculationTriggers::class, 'settingChanged']);

        Event::listen('eloquent.saved: '.Employee::class, [CalculationTriggers::class, 'employeeSaved']);
        Event::listen('eloquent.restored: '.Employee::class, [CalculationTriggers::class, 'employeeRestored']);
        Event::listen('eloquent.saved: '.Department::class, [CalculationTriggers::class, 'departmentSaved']);

        foreach (['saved', 'deleted'] as $event) {
            Event::listen("eloquent.{$event}: ".Holiday::class, [CalculationTriggers::class, 'holidayChanged']);
            Event::listen("eloquent.{$event}: ".WorkScheduleVersion::class, [CalculationTriggers::class, 'versionChanged']);
            Event::listen("eloquent.{$event}: ".WorkScheduleDay::class, [CalculationTriggers::class, 'scheduleDayChanged']);
            Event::listen("eloquent.{$event}: ".ScheduleAssignment::class, [CalculationTriggers::class, 'assignmentChanged']);
            Event::listen("eloquent.{$event}: ".ScheduleOverride::class, [CalculationTriggers::class, 'overrideChanged']);
        }
    }
}
