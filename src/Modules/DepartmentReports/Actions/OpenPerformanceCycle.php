<?php

declare(strict_types=1);

namespace Modules\DepartmentReports\Actions;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Modules\DepartmentReports\Models\DepartmentCycle;
use Modules\DepartmentReports\Services\CycleCalendar;
use Modules\DepartmentReports\Services\Cycles;
use Modules\DepartmentReports\Services\DepartmentCompletion;
use Modules\DepartmentReports\Services\Evaluatees;
use Modules\DepartmentReports\Services\ReportCompiler;
use Modules\Employees\Enums\EmployeeStatus;
use Modules\Employees\Models\Employee;
use Modules\Organization\Models\Department;
use Modules\Performance\Actions\OpenEvaluationForms;
use Modules\Performance\Contracts\EvaluationProgress;
use Modules\Performance\Models\PerformanceCycle;

/**
 * performance:open-cycle (daily 00:30): opens LAST month's cycle once (M1): the evaluation forms (Performance's
 * OpenEvaluationForms), one department_cycle per department with an active manager that has forms to evaluate or
 * direct staff, and its compiled draft report. Idempotent; a missed night is caught up the next day.
 * A cycle opened WITHOUT any form (a fresh install whose employees were imported after the night run) is opened again
 * the next run, so the go-live month still gets its forms; once it has forms it is never reopened.
 */
final readonly class OpenPerformanceCycle
{
    public function __construct(
        private Cycles $cycles,
        private CycleCalendar $calendar,
        private OpenEvaluationForms $forms,
        private EvaluationProgress $progress,
        private ReportCompiler $reports,
        private DepartmentCompletion $completion,
        private Evaluatees $evaluatees,
    ) {}

    public function handle(CarbonImmutable $today): ?PerformanceCycle
    {
        $month = $today->startOfMonth()->subMonth();

        return DB::transaction(function () use ($month): ?PerformanceCycle {
            $cycle = $this->cycles->forMonth($month->year, $month->month);

            if ($cycle->opened_at !== null && $this->progress->departmentsWithForms($cycle->id) !== []) {
                return null;
            }

            // Dates set at the month-end alert are recomputed: holidays or the deadline setting may have changed since.
            $cycle->forceFill([
                'opened_at' => $cycle->opened_at ?? now(),
                'deadline_on' => $this->calendar->deadline($month->year, $month->month)->toDateString(),
                'escalation_on' => $this->calendar->escalationDay($month->year, $month->month)->toDateString(),
            ])->save();
            $this->forms->handle($cycle);
            $evaluators = $this->progress->evaluatorsWithForms($cycle->id);

            foreach (Department::query()->where('is_active', true)->whereNotNull('manager_employee_id')->orderBy('code')->get() as $department) {
                $managerId = $department->manager_employee_id;

                if ($managerId === null || ! $this->evaluatees->isActive($managerId)) {
                    continue;
                }

                $hasStaff = Employee::query()->where('department_id', $department->id)->where('status', EmployeeStatus::Active)->whereKeyNot($managerId)->exists();

                if (! $hasStaff && ! in_array($managerId, $evaluators, true)) {
                    continue;
                }

                $departmentCycle = DepartmentCycle::query()->firstOrCreate(
                    ['cycle_id' => $cycle->id, 'department_id' => $department->id],
                    ['manager_employee_id' => $managerId],
                );

                $this->reports->compileReport($department, $cycle);
                $this->completion->recompute($departmentCycle);
            }

            return $cycle;
        });
    }
}
