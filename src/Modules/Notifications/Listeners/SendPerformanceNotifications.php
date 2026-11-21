<?php

declare(strict_types=1);

namespace Modules\Notifications\Listeners;

use Modules\DepartmentReports\Events\DepartmentReminderDue;
use Modules\DepartmentReports\Events\DepartmentReportSubmitted;
use Modules\DepartmentReports\Events\DepartmentsEscalated;
use Modules\DepartmentReports\Events\EvaluationAcknowledgmentDue;
use Modules\DepartmentReports\Events\MonthEndAlertDue;
use Modules\DepartmentReports\Models\DepartmentCycle;
use Modules\DepartmentReports\Models\DepartmentReport;
use Modules\Identity\Enums\Permission;
use Modules\Identity\Enums\Role;
use Modules\Identity\Models\User;
use Modules\Notifications\NotificationMessage;
use Modules\Notifications\Notifier;
use Modules\Organization\Models\Department;
use Modules\Performance\Enums\EvaluationStatus;
use Modules\Performance\Events\EvaluationCommented;
use Modules\Performance\Events\EvaluationReopened;
use Modules\Performance\Events\EvaluationResponded;
use Modules\Performance\Events\EvaluationSubmitted;
use Modules\Performance\Models\EmployeeEvaluation;
use Modules\Performance\Models\PerformanceCycle;

/**
 * Phase 6 notifications (M1, M3, M8). Messages carry counts, names, the month and links only: NEVER grades.
 */
final readonly class SendPerformanceNotifications
{
    public function __construct(private Notifier $notifier) {}

    /** Last working day of the month: one combined alert per manager (evaluations + report). */
    public function monthEnd(MonthEndAlertDue $event): void
    {
        $cycle = PerformanceCycle::query()->find($event->cycleId);

        if (! $cycle instanceof PerformanceCycle) {
            return;
        }

        $this->notifier->send($this->usersOf([$event->managerEmployeeId]), new NotificationMessage(
            kind: 'performance.month_end',
            titleKey: 'department_reports.notifications.month_end.title',
            bodyKey: 'department_reports.notifications.month_end.body',
            params: [
                'month' => $this->month($cycle),
                'evaluations' => $event->evaluationsToDo,
                'departments' => count($event->departmentIds),
                'deadline' => $cycle->deadline_on->toDateString(),
            ],
            subjectType: 'performance_cycle',
            subjectId: $cycle->id,
            // Phase 9: straight to the list of forms to fill (they open on the 1st).
            urlPath: '/evaluations?cycle_id='.$cycle->id,
        ));
    }

    /** Daily (working days): ONE reminder per manager listing their incomplete departments (evaluations / report). */
    public function reminder(DepartmentReminderDue $event): void
    {
        $cycle = PerformanceCycle::query()->find($event->cycleId);

        if (! $cycle instanceof PerformanceCycle) {
            return;
        }

        $departmentCycles = DepartmentCycle::query()->with('department')->whereKey($event->departmentCycleIds)->get();

        if ($departmentCycles->isEmpty()) {
            return;
        }

        $lines = $departmentCycles->map(fn (DepartmentCycle $c): array => [
            'name' => $this->departmentName($c->department),
            'remaining' => max(0, $c->evaluations_total - $c->evaluations_submitted),
            'report' => $c->report_submitted_at !== null,
        ]);
        $describe = function (string $locale) use ($lines): string {
            return $lines->map(fn (array $l): string => __('department_reports.notifications.reminder_line', [
                'department' => $locale === 'en' && $l['name']['en'] !== null && $l['name']['en'] !== '' ? $l['name']['en'] : $l['name']['ar'],
                'remaining' => $l['remaining'],
                'report' => __($l['report'] ? 'department_reports.notifications.report_done' : 'department_reports.notifications.report_pending', [], $locale),
            ], $locale))->implode($locale === 'en' ? '; ' : '؛ ');
        };

        $this->notifier->send($this->usersOf([$event->managerEmployeeId]), new NotificationMessage(
            kind: 'performance.reminder',
            titleKey: 'department_reports.notifications.reminder.title',
            bodyKey: 'department_reports.notifications.reminder.body',
            params: ['month' => $this->month($cycle), 'deadline' => $cycle->deadline_on->toDateString()],
            localizedParams: ['departments' => ['ar' => $describe('ar'), 'en' => $describe('en')]],
            subjectType: 'performance_cycle',
            subjectId: $cycle->id,
            urlPath: '/department-reports?cycle_id='.$cycle->id,
        ));
    }

    /** A department report was submitted: HR (department_reports.view_all holders) is told (Phase 9). */
    public function reportSubmitted(DepartmentReportSubmitted $event): void
    {
        $report = DepartmentReport::query()->with(['department', 'cycle'])->find($event->reportId);

        if (! $report instanceof DepartmentReport) {
            return;
        }

        $this->notifier->send($this->usersWithPermission(Permission::DepartmentReportsViewAll), new NotificationMessage(
            kind: 'performance.report_submitted',
            titleKey: 'department_reports.notifications.report_submitted.title',
            bodyKey: 'department_reports.notifications.report_submitted.body',
            params: ['month' => $this->month($report->cycle)],
            localizedParams: ['department' => $this->departmentName($report->department)],
            subjectType: 'department_report',
            subjectId: $report->id,
            urlPath: "/department-reports/{$report->id}",
        ));
    }

    /** Escalation day: one alert to HR listing the late departments. */
    public function escalated(DepartmentsEscalated $event): void
    {
        $cycle = PerformanceCycle::query()->find($event->cycleId);

        if (! $cycle instanceof PerformanceCycle) {
            return;
        }

        $names = DepartmentCycle::query()->with('department')->whereKey($event->lateDepartmentCycleIds)->get()
            ->map(fn (DepartmentCycle $c): array => $this->departmentName($c->department));

        $this->notifier->send($this->usersWithRole(Role::Hr), new NotificationMessage(
            kind: 'performance.escalated',
            titleKey: 'department_reports.notifications.escalated.title',
            bodyKey: 'department_reports.notifications.escalated.body',
            params: [
                'month' => $this->month($cycle),
                'count' => count($event->lateDepartmentCycleIds),
                'administration' => $event->administrationFormsRemaining,
            ],
            localizedParams: ['departments' => [
                'ar' => $names->pluck('ar')->implode('، ') ?: '-',
                'en' => $names->map(fn (array $n): string => $n['en'] ?? $n['ar'])->implode(', ') ?: '-',
            ]],
            subjectType: 'performance_cycle',
            subjectId: $cycle->id,
            urlPath: "/performance/cycles/{$cycle->id}",
        ));
    }

    /** The employee's evaluation was submitted (not when the form was excluded). */
    public function submitted(EvaluationSubmitted $event): void
    {
        $evaluation = $this->evaluation($event->evaluationId);

        if ($evaluation === null || $evaluation->status !== EvaluationStatus::Submitted) {
            return;
        }

        $this->notifier->send($this->usersOf([$evaluation->employee_id]), $this->evaluationMessage($evaluation, 'submitted'));
    }

    /** 2 working days after submission, not acknowledged: one reminder to the employee. */
    public function acknowledgmentDue(EvaluationAcknowledgmentDue $event): void
    {
        $evaluation = $this->evaluation($event->evaluationId);

        if ($evaluation === null || $evaluation->acknowledged_at !== null) {
            return;
        }

        $this->notifier->send($this->usersOf([$evaluation->employee_id]), $this->evaluationMessage($evaluation, 'acknowledgment_due'));
    }

    /** An objection reaches HR (evaluations.respond); a plain comment notifies no one. */
    public function commented(EvaluationCommented $event): void
    {
        $evaluation = $this->evaluation($event->evaluationId);

        if ($evaluation === null || ! $event->isObjection) {
            return;
        }

        $this->notifier->send($this->usersWithPermission(Permission::EvaluationsRespond), $this->evaluationMessage($evaluation, 'objection', withEmployee: true));
    }

    /** HR responded: the employee and the evaluator. */
    public function responded(EvaluationResponded $event): void
    {
        $evaluation = $this->evaluation($event->evaluationId);

        if ($evaluation === null) {
            return;
        }

        $this->notifier->send($this->usersOf([$evaluation->employee_id]), $this->evaluationMessage($evaluation, 'responded'));

        if ($evaluation->evaluator_employee_id !== null) {
            $this->notifier->send($this->usersOf([$evaluation->evaluator_employee_id]), $this->evaluationMessage($evaluation, 'responded_evaluator', withEmployee: true));
        }
    }

    /** HR reopened a form: its evaluator only. */
    public function reopened(EvaluationReopened $event): void
    {
        $evaluation = $this->evaluation($event->evaluationId);

        if ($evaluation === null || $evaluation->evaluator_employee_id === null) {
            return;
        }

        $this->notifier->send($this->usersOf([$evaluation->evaluator_employee_id]), $this->evaluationMessage($evaluation, 'reopened', withEmployee: true));
    }

    private function evaluation(string $id): ?EmployeeEvaluation
    {
        return EmployeeEvaluation::query()->with(['cycle', 'employee'])->find($id);
    }

    private function evaluationMessage(EmployeeEvaluation $evaluation, string $kind, bool $withEmployee = false): NotificationMessage
    {
        return new NotificationMessage(
            kind: "performance.evaluation_{$kind}",
            titleKey: "department_reports.notifications.evaluation_{$kind}.title",
            bodyKey: "department_reports.notifications.evaluation_{$kind}.body",
            params: ['month' => $this->month($evaluation->cycle)],
            localizedParams: $withEmployee ? ['employee' => ['ar' => $evaluation->employee->full_name_ar, 'en' => $evaluation->employee->full_name_en]] : [],
            subjectType: 'employee_evaluation',
            subjectId: $evaluation->id,
            urlPath: "/evaluations/{$evaluation->id}",
        );
    }

    private function month(PerformanceCycle $cycle): string
    {
        return sprintf('%04d-%02d', $cycle->year, $cycle->month);
    }

    /** @return array{ar: string, en: string|null} */
    private function departmentName(Department $department): array
    {
        return ['ar' => $department->name_ar, 'en' => $department->name_en];
    }

    /**
     * @param  list<string>  $employeeIds
     * @return list<User>
     */
    private function usersOf(array $employeeIds): array
    {
        return array_values(User::query()->whereIn('employee_id', $employeeIds)->where('is_active', true)->get()->all());
    }

    /** @return list<User> */
    private function usersWithRole(Role $role): array
    {
        return array_values(User::role($role->value)->where('is_active', true)->get()->all());
    }

    /** @return list<User> */
    private function usersWithPermission(Permission $permission): array
    {
        return array_values(User::permission($permission->value)->where('is_active', true)->get()->all());
    }
}
