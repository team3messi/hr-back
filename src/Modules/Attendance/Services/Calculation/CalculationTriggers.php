<?php

declare(strict_types=1);

namespace Modules\Attendance\Services\Calculation;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Modules\Attendance\Actions\RecalculateAttendance;
use Modules\Attendance\Events\PunchesRecorded;
use Modules\Calendar\Enums\AssignmentScope;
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
use Modules\Leave\Models\LeaveRequest;
use Modules\Organization\Models\Department;
use Modules\Shared\Events\SettingChanged;
use Modules\Workflow\Events\InstanceApproved;
use Modules\Workflow\Events\InstanceCancelled;
use Modules\Workflow\Models\ApprovalInstance;

/**
 * T9 recalculation triggers.
 *
 * Synchronous (small): punches (each punch date and the day before, for night shifts; more than 7 dates in one
 * event → queued for that employee from the day before the first date to the last) and leave changes (the leave's
 * dates). Queued (wide, RecalculateAttendanceJob): holidays, weekend / grace / overtime settings, schedule
 * versions and days (only for who uses that schedule), assignments and overrides, employees (employment dates,
 * department, restore) and department moves, over the RECALCULATION WINDOW = first day of the previous month to
 * today (today only with punches, future never).
 */
final readonly class CalculationTriggers
{
    /** Settings whose change alters computed days. */
    public const array SETTINGS = ['weekend_days', 'attendance_grace_minutes', 'attendance_overtime_threshold_minutes'];

    /** PunchesRecorded with more distinct dates than this is recalculated on the queue (whole-history pushes, imports). */
    public const int MAX_INLINE_PUNCH_DATES = 7;

    public function __construct(private RecalculateAttendance $recalculate) {}

    public function punchesRecorded(PunchesRecorded $event): void
    {
        $employee = Employee::query()->find($event->employeeId);

        if (! $employee instanceof Employee) {
            return;
        }

        $dates = [];

        foreach ($event->dates as $date) {
            $day = CarbonImmutable::parse($date);
            // A punch after midnight can belong to the previous day's night shift.
            $dates[$day->subDay()->toDateString()] = true;
            $dates[$day->toDateString()] = true;
        }

        // A device pushing its whole history (or a big import) must not make the request long: queue it.
        if (count($event->dates) > self::MAX_INLINE_PUNCH_DATES) {
            $keys = array_keys($dates);
            sort($keys);
            RecalculateAttendanceJob::dispatch([$employee->id], $keys[0], $keys[count($keys) - 1])->afterCommit();

            return;
        }

        foreach (array_keys($dates) as $date) {
            $day = CarbonImmutable::parse($date);
            $this->recalculate->forEmployee($employee, $day, $day);
        }
    }

    public function instanceApproved(InstanceApproved $event): void
    {
        $this->leaveInstance($event->instanceId);
    }

    public function instanceCancelled(InstanceCancelled $event): void
    {
        $this->leaveInstance($event->instanceId);
    }

    public function leaveRecorded(LeaveRecorded $event): void
    {
        $this->leave($event->leaveRequestId);
    }

    public function leaveCancelled(LeaveCancelled $event): void
    {
        $this->leave($event->leaveRequestId);
    }

    public function leaveRefunded(LeaveRefunded $event): void
    {
        $this->leave($event->leaveRequestId);
    }

    public function leaveShortened(LeaveShortened $event): void
    {
        $this->leave($event->leaveRequestId, CarbonImmutable::parse($event->oldEndsOn));
    }

    public function holidayChanged(Holiday $holiday): void
    {
        $this->queue(null, $holiday->repeats_yearly ? null : $holiday->starts_on, $holiday->repeats_yearly ? null : $holiday->ends_on);
    }

    public function settingChanged(SettingChanged $event): void
    {
        if (in_array($event->key, self::SETTINGS, true)) {
            $this->queue(null);
        }
    }

    public function versionChanged(WorkScheduleVersion $version): void
    {
        $this->scheduleChanged($version->work_schedule_id, $version->effective_from);
    }

    public function scheduleDayChanged(WorkScheduleDay $day): void
    {
        $version = $day->version;

        if ($version instanceof WorkScheduleVersion) {
            $this->scheduleChanged($version->work_schedule_id, $version->effective_from);
        }
    }

    public function assignmentChanged(ScheduleAssignment $assignment): void
    {
        $scopes = [[$assignment->scope, $assignment->department_id, $assignment->employee_id]];

        if ($assignment->wasChanged() || ! $assignment->exists) {
            $original = $assignment->getOriginal();
            $scope = $original['scope'] ?? null;
            $scopes[] = [
                $scope instanceof AssignmentScope ? $scope : AssignmentScope::tryFrom(is_string($scope) ? $scope : ''),
                is_string($original['department_id'] ?? null) ? $original['department_id'] : null,
                is_string($original['employee_id'] ?? null) ? $original['employee_id'] : null,
            ];
        }

        $employeeIds = [];

        foreach ($scopes as [$scope, $departmentId, $employeeId]) {
            if ($scope === AssignmentScope::Company || $scope === null) {
                $this->queue(null);

                return;
            }

            $employeeIds = [...$employeeIds, ...match ($scope) {
                AssignmentScope::Employee => $employeeId === null ? [] : [$employeeId],
                AssignmentScope::Department => $departmentId === null ? [] : $this->employeesOf($departmentId),
            }];
        }

        if ($employeeIds !== []) {
            $this->queue(array_values(array_unique($employeeIds)));
        }
    }

    public function overrideChanged(ScheduleOverride $override): void
    {
        $from = $override->starts_on;
        $to = $override->ends_on;
        $original = $override->getOriginal();

        foreach (['starts_on', 'ends_on'] as $key) {
            $value = $original[$key] ?? null;

            if ($value instanceof CarbonInterface) {
                $from = $key === 'starts_on' ? $from->min($value) : $from;
                $to = $key === 'ends_on' ? $to->max($value) : $to;
            }
        }

        $this->queue(null, $from, $to);
    }

    /**
     * Hours of a schedule changed: recalculate only who uses it (nobody → nothing; an override or a company
     * assignment → everyone; department / employee assignments → those employees).
     */
    private function scheduleChanged(string $scheduleId, CarbonInterface $from): void
    {
        if (ScheduleOverride::query()->where('work_schedule_id', $scheduleId)->exists()
            || ScheduleAssignment::query()->where('work_schedule_id', $scheduleId)->where('scope', AssignmentScope::Company)->exists()) {
            $this->queue(null, $from);

            return;
        }

        $employeeIds = [];

        foreach (ScheduleAssignment::query()->where('work_schedule_id', $scheduleId)->get() as $assignment) {
            $employeeIds = [...$employeeIds, ...match ($assignment->scope) {
                AssignmentScope::Employee => $assignment->employee_id === null ? [] : [$assignment->employee_id],
                AssignmentScope::Department => $assignment->department_id === null ? [] : $this->employeesOf($assignment->department_id),
                AssignmentScope::Company => [],
            }];
        }

        if ($employeeIds !== []) {
            $this->queue(array_values(array_unique($employeeIds)), $from);
        }
    }

    /**
     * Employment dates or department changed: queue the employee from the earliest affected date (min of the old
     * and new hire / termination date; the window start for a department move, whose schedules may differ).
     */
    public function employeeSaved(Employee $employee): void
    {
        if (! $employee->wasChanged(['hire_date', 'terminated_at', 'department_id'])) {
            return;
        }

        $dates = [];

        foreach (['hire_date', 'terminated_at'] as $field) {
            if ($employee->wasChanged($field)) {
                $dates[] = $employee->getAttribute($field);
                $dates[] = $employee->getOriginal($field);
            }
        }

        $dates = array_filter($dates, fn (mixed $d): bool => $d instanceof CarbonInterface);
        $from = $employee->wasChanged('department_id') || $dates === [] ? null : min(array_map(fn (CarbonInterface $d): string => $d->format('Y-m-d'), $dates));

        $this->queue([$employee->id], $from === null ? null : CarbonImmutable::parse($from), unbounded: $from !== null);
    }

    /** Soft-deleted employees are not recalculated (their rows stay as history); a restore recalculates the window. */
    public function employeeRestored(Employee $employee): void
    {
        $this->queue([$employee->id]);
    }

    /** A department moved in the tree: its whole subtree may inherit other schedules / overrides (S8). */
    public function departmentSaved(Department $department): void
    {
        if ($department->wasChanged('parent_id')) {
            $employeeIds = $this->employeesOf($department->id);

            if ($employeeIds !== []) {
                $this->queue($employeeIds);
            }
        }
    }

    private function leaveInstance(string $instanceId): void
    {
        $instance = ApprovalInstance::query()->find($instanceId);

        if ($instance instanceof ApprovalInstance && $instance->subject_type === (new LeaveRequest)->getMorphClass()) {
            $this->leave($instance->subject_id);
        }
    }

    private function leave(string $leaveRequestId, ?CarbonImmutable $previousEnd = null): void
    {
        $request = LeaveRequest::query()->with('employee')->find($leaveRequestId);

        if (! $request instanceof LeaveRequest) {
            return;
        }

        $from = CarbonImmutable::parse($request->starts_on->toDateString());
        $to = CarbonImmutable::parse($request->ends_on->toDateString());

        if ($previousEnd instanceof CarbonImmutable && $previousEnd->gt($to)) {
            $to = $previousEnd;
        }

        $this->recalculate->forEmployee($request->employee, $from, $to);
    }

    /**
     * Queues a recalculation of the window, narrowed to [$from, $to] when given ($unbounded: $from may be before
     * the window, e.g. a corrected hire date).
     *
     * @param  list<string>|null  $employeeIds
     */
    private function queue(?array $employeeIds, ?CarbonInterface $from = null, ?CarbonInterface $to = null, bool $unbounded = false): void
    {
        $today = CarbonImmutable::today();
        $windowFrom = $today->subMonthNoOverflow()->startOfMonth();
        $start = $from === null ? $windowFrom : CarbonImmutable::parse($from->format('Y-m-d'));
        $start = $unbounded ? $start : $start->max($windowFrom);
        $end = $to === null ? $today : CarbonImmutable::parse($to->format('Y-m-d'))->min($today);

        if ($end->lt($start)) {
            return;
        }

        RecalculateAttendanceJob::dispatch($employeeIds, $start->toDateString(), $end->toDateString())->afterCommit();
    }

    /** @return list<string> */
    private function employeesOf(string $departmentId): array
    {
        return array_values(Employee::query()
            ->whereIn('department_id', Department::subtreeIdsOf([$departmentId]))
            ->pluck('id')
            ->filter(fn (mixed $id): bool => is_string($id))
            ->all());
    }
}
