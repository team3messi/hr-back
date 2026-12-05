<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Database\Seeders\LeaveSetupSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Modules\Calendar\Models\ScheduleAssignment;
use Modules\Calendar\Models\WorkSchedule;
use Modules\Employees\Enums\EmploymentType;
use Modules\Employees\Enums\Gender;
use Modules\Employees\Models\Employee;
use Modules\Employees\Models\EmployeeJobHistory;
use Modules\Identity\Enums\Role;
use Modules\Identity\Models\User;
use Modules\Leave\Enums\DayPart;
use Modules\Leave\Enums\LeaveRequestStatus;
use Modules\Leave\Enums\YearEndChoice;
use Modules\Leave\Models\LeaveEntitlementDefault;
use Modules\Leave\Models\LeaveRequest;
use Modules\Leave\Models\LeaveRequestDay;
use Modules\Leave\Models\LeaveType;
use Modules\Leave\Models\LeaveYearEndChoice;
use Modules\Leave\Services\BalanceCalculator;
use Modules\Organization\Models\Department;
use Modules\Workflow\Enums\StepStatus;
use Modules\Workflow\Services\ApprovalEngine;

require_once __DIR__.'/../../Employees/Support/helpers.php';

/*
| Helpers for the Leave tests. Prefixed `lv`. Wave A has no submit endpoint yet, so requests
| are inserted directly with their counted days.
*/

if (! function_exists('lvSetup')) {
    /** Roles, the 5 system leave types with their defaults, and a company schedule Sat–Thu 08:00–16:00 since 2000. */
    function lvSetup(): WorkSchedule
    {
        test()->seed([RolesAndPermissionsSeeder::class, LeaveSetupSeeder::class]);
        // The calculation tests keep the pre-V53 rate of 21 days a year (1.75 a month); V53's seeded 24 days
        // (2 a month) is asserted in YearEndTest.
        LeaveEntitlementDefault::query()->where('leave_type_id', lvType('annual')->id)->where('amount', 24)->update(['amount' => 21]);
        $schedule = WorkSchedule::factory()->withHours()->create();
        ScheduleAssignment::factory()->create(['work_schedule_id' => $schedule->id, 'effective_from' => '2000-01-01']);

        return $schedule;
    }

    /** V53: the employee chose to carry $year's remaining annual leave over (else the year closes as a payout). */
    function lvChooseCarryOver(Employee $employee, int $year): void
    {
        LeaveYearEndChoice::query()->create([
            'employee_id' => $employee->id,
            'leave_type_id' => lvType('annual')->id,
            'year' => $year,
            'choice' => YearEndChoice::CarryOver,
            'chosen_at' => now(),
        ]);
    }

    function lvType(string $code): LeaveType
    {
        return LeaveType::query()->where('code', $code)->firstOrFail();
    }

    /**
     * An active employee with one job-history period from the hire date. $periods adds employment-type
     * changes: ['2026-07-01' => EmploymentType::permanent()] closes the previous period the day before.
     *
     * @param  array<string, mixed>  $attributes
     * @param  array<string, EmploymentType>  $periods
     */
    function lvEmployee(array $attributes = [], ?EmploymentType $type = null, string $hire = '2020-01-01', array $periods = []): Employee
    {
        $type ??= EmploymentType::permanent();
        $current = $type;
        $last = end($periods);

        if ($last instanceof EmploymentType) {
            $current = $last;
        }

        $employee = Employee::factory()->create(['hire_date' => $hire, 'employment_type' => $current, ...$attributes]);
        $start = $hire;
        $periodType = $type;

        foreach ($periods as $from => $nextType) {
            EmployeeJobHistory::factory()->create([
                'employee_id' => $employee->id, 'department_id' => $employee->department_id, 'job_title_id' => $employee->job_title_id,
                'employment_type' => $periodType, 'started_on' => $start,
                'ended_on' => CarbonImmutable::parse($from)->subDay()->toDateString(),
            ]);
            $start = $from;
            $periodType = $nextType;
        }

        EmployeeJobHistory::factory()->create([
            'employee_id' => $employee->id, 'department_id' => $employee->department_id, 'job_title_id' => $employee->job_title_id,
            'employment_type' => $periodType, 'started_on' => $start, 'ended_on' => null,
        ]);

        return $employee;
    }

    /**
     * A request with one active counted day per date (amount 1, or 0.5 for halves, or minutes for hourly).
     *
     * @param  list<string>  $dates
     */
    function lvRequest(
        Employee $employee,
        LeaveType $type,
        array $dates,
        LeaveRequestStatus $status = LeaveRequestStatus::Approved,
        DayPart $part = DayPart::Full,
        ?float $amountPerDay = null,
        ?string $startsAt = null,
        ?string $endsAt = null,
    ): LeaveRequest {
        $amount = $amountPerDay ?? ($part === DayPart::Full ? 1.0 : 0.5);

        $request = LeaveRequest::query()->create([
            'employee_id' => $employee->id,
            'leave_type_id' => $type->id,
            'starts_on' => $dates[0],
            'ends_on' => $dates[count($dates) - 1],
            'day_part' => $part,
            'starts_at' => $startsAt,
            'ends_at' => $endsAt,
            'amount' => $amount * count($dates),
            'status' => $status,
        ]);

        foreach ($dates as $date) {
            $day = CarbonImmutable::parse($date);
            LeaveRequestDay::query()->create([
                'leave_request_id' => $request->id,
                'employee_id' => $employee->id,
                'leave_type_id' => $type->id,
                'date' => $date,
                'year' => $day->year,
                'month' => $day->month,
                'part' => $part,
                'amount' => $amount,
                'is_active' => true,
            ]);
        }

        return $request;
    }
}

if (! function_exists('lvTeam')) {
    /**
     * A department with a manager (account) and an employee (account), plus an HR user, for request flows.
     *
     * @return array{department: Department, manager: Employee, managerUser: User, employee: Employee, user: User, hr: User}
     */
    function lvTeam(array $employeeAttributes = []): array
    {
        $department = Department::factory()->create();
        $manager = lvEmployee(['department_id' => $department->id]);
        makeDepartmentManager($manager, $department);
        $employee = lvEmployee(['department_id' => $department->id, 'gender' => Gender::Male, ...$employeeAttributes]);

        return [
            'department' => $department,
            'manager' => $manager,
            'managerUser' => userWithRoles(employee: $manager),
            'employee' => $employee,
            'user' => userWithRoles(employee: $employee),
            'hr' => userWithRoles([Role::Hr]),
        ];
    }

    /** Approves the pending step of the request as $user (through the engine). */
    function lvApprove(LeaveRequest $request, User $user): void
    {
        $step = $request->approvalInstance()->firstOrFail()->steps()->where('status', StepStatus::Pending)->firstOrFail();
        app(ApprovalEngine::class)->approve($step, $user);
    }

    function lvReject(LeaveRequest $request, User $user, string $reason = 'No'): void
    {
        $step = $request->approvalInstance()->firstOrFail()->steps()->where('status', StepStatus::Pending)->firstOrFail();
        app(ApprovalEngine::class)->reject($step, $user, $reason);
    }

    function lvAvailable(Employee $employee, string $code, string $date = '2026-11-19'): float
    {
        return app(BalanceCalculator::class)->balance($employee, lvType($code), CarbonImmutable::parse($date))->available;
    }
}
