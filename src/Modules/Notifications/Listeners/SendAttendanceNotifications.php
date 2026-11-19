<?php

declare(strict_types=1);

namespace Modules\Notifications\Listeners;

use Carbon\CarbonImmutable;
use Modules\Attendance\Actions\CheckCorrectionRequest;
use Modules\Attendance\Events\DayIncomplete;
use Modules\Attendance\Events\EmployeeAbsent;
use Modules\Attendance\Events\LatenessThresholdExceeded;
use Modules\Employees\Models\Employee;
use Modules\Identity\Enums\Role;
use Modules\Identity\Models\User;
use Modules\Notifications\CurrentManager;
use Modules\Notifications\NotificationMessage;
use Modules\Notifications\Notifier;
use Modules\Shared\Services\Settings;

/**
 * Attendance notifications (Phase 3, all events dispatched after commit by the calculation):
 *  - EmployeeAbsent (T2, the next morning) → the employee (they can still submit leave or a correction) and their
 *    current manager (nearest manager up the tree);
 *  - DayIncomplete (T4) → the employee, with the correction deadline;
 *  - LatenessThresholdExceeded (T3, once per month) → the current manager and active hr users.
 * Managers' texts carry only the date / minutes, nothing else (Q7). Links open the employee's attendance day.
 */
final readonly class SendAttendanceNotifications
{
    public function __construct(
        private Notifier $notifier,
        private CurrentManager $currentManager,
        private CheckCorrectionRequest $corrections,
        private Settings $settings,
    ) {}

    public function absent(EmployeeAbsent $event): void
    {
        $employee = $this->employee($event->employeeId);

        if (! $employee instanceof Employee) {
            return;
        }

        $this->notifier->send($this->own($employee), $this->message($employee, 'attendance_absent', 'employee', $event->date));

        $manager = $this->currentManager->of($employee);

        if ($manager?->user instanceof User) {
            $this->notifier->send([$manager->user], $this->message($employee, 'attendance_absent', 'manager', $event->date));
        }
    }

    public function incomplete(DayIncomplete $event): void
    {
        $employee = $this->employee($event->employeeId);

        if (! $employee instanceof Employee) {
            return;
        }

        $deadline = $this->corrections->deadline(CarbonImmutable::parse($event->date));

        $this->notifier->send($this->own($employee), $deadline === null
            ? $this->message($employee, 'attendance_incomplete', 'employee_no_deadline', $event->date)
            : $this->message($employee, 'attendance_incomplete', 'employee', $event->date, ['deadline' => $deadline->toDateString()]));
    }

    public function latenessExceeded(LatenessThresholdExceeded $event): void
    {
        $employee = $this->employee($event->employeeId);

        if (! $employee instanceof Employee) {
            return;
        }

        $threshold = $this->settings->get('attendance_lateness_warning_minutes');
        $firstOfMonth = sprintf('%04d-%02d-01', $event->year, $event->month);
        $manager = $this->currentManager->of($employee);
        $recipients = [
            ...($manager?->user instanceof User ? [$manager->user] : []),
            // never the late employee themself, even if they are in HR
            ...User::role(Role::Hr->value)->where('is_active', true)
                ->where(fn ($query) => $query->whereNull('employee_id')->orWhere('employee_id', '!=', $employee->id))
                ->get()->all(),
        ];

        $this->notifier->send($recipients, $this->message($employee, 'attendance_lateness', 'manager', $firstOfMonth, [
            'minutes' => $event->minutes,
            'month' => sprintf('%04d-%02d', $event->year, $event->month),
            'threshold' => is_int($threshold) ? $threshold : 60,
        ]));
    }

    private function employee(string $id): ?Employee
    {
        return Employee::query()->withTrashed()->with(['user', 'department'])->find($id);
    }

    /** @return list<User> */
    private function own(Employee $employee): array
    {
        return $employee->user instanceof User ? [$employee->user] : [];
    }

    /** @param  array<string, string|int>  $params */
    private function message(Employee $employee, string $kind, string $audience, string $date, array $params = []): NotificationMessage
    {
        return new NotificationMessage(
            kind: $kind,
            titleKey: "notifications.{$kind}.{$audience}.title",
            bodyKey: "notifications.{$kind}.{$audience}.body",
            params: ['date' => $date, ...$params],
            localizedParams: ['employee' => ['ar' => $employee->full_name_ar, 'en' => $employee->full_name_en]],
            subjectType: 'attendance_day',
            subjectId: $employee->id,
            urlPath: "/attendance/{$employee->id}?date={$date}",
        );
    }
}
