<?php

declare(strict_types=1);

namespace Modules\Performance\Actions;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\DepartmentReports\Services\Cycles;
use Modules\Employees\Enums\EmployeeStatus;
use Modules\Employees\Models\Employee;
use Modules\Identity\Enums\Role;
use Modules\Identity\Models\User;
use Modules\Performance\Enums\EvaluationStatus;
use Modules\Performance\Models\EmployeeEvaluation;
use Modules\Performance\Services\EvaluatorResolver;
use Modules\Performance\Services\YearFreeze;

/**
 * V41: HR or one of the employee's managers adds an employee's evaluation form for a month (this month or an earlier
 * one) without waiting for the monthly opening (M1). The form is the same draft the opening creates; filling,
 * submitting and everything after follow the usual rules (M2, M3).
 *  - added by one of the employee's managers: that manager evaluates it;
 *  - added by HR: the usual evaluator (EvaluatorResolver), or Administration when there is none;
 *  - one form per employee per month; never for the CEO or the Deputy CEO; never for a month whose year is final;
 *  - the month's cycle is created when missing (not opened: the monthly opening still runs and skips this form).
 */
final readonly class AddEvaluation
{
    public function __construct(
        private Cycles $cycles,
        private OpenEvaluationForms $forms,
        private EvaluatorResolver $evaluators,
        private YearFreeze $freeze,
    ) {}

    /** @throws ValidationException */
    public function handle(User $actor, Employee $employee, int $year, int $month): EmployeeEvaluation
    {
        $first = now()->setDate($year, $month, 1)->startOfDay();

        if ($first->greaterThan(now()->startOfMonth())) {
            throw ValidationException::withMessages(['month' => __('performance.add_future_month')]);
        }

        if ($this->freeze->isFrozen($year)) {
            throw ValidationException::withMessages(['year' => __('performance.add_year_frozen', ['year' => $year])]);
        }

        if ($employee->status !== EmployeeStatus::Active || $employee->hire_date->greaterThan($first->copy()->endOfMonth())) {
            throw ValidationException::withMessages(['employee' => __('performance.add_not_evaluable')]);
        }

        $isExecutive = User::query()->where('employee_id', $employee->id)
            ->role([Role::Ceo->value, Role::DeputyCeo->value])->exists();

        if ($isExecutive) {
            throw ValidationException::withMessages(['employee' => __('performance.add_executive')]);
        }

        return DB::transaction(function () use ($actor, $employee, $year, $month): EmployeeEvaluation {
            $cycle = $this->cycles->forMonth($year, $month);
            $this->forms->freezeCriteria($cycle);

            if ($cycle->criteria_snapshot === null || $cycle->criteria_snapshot === []) {
                throw ValidationException::withMessages(['month' => __('performance.add_no_criteria')]);
            }

            if (EmployeeEvaluation::query()->where('cycle_id', $cycle->id)->where('employee_id', $employee->id)->exists()) {
                throw ValidationException::withMessages(['month' => __('performance.add_already_exists')]);
            }

            $byManager = $actor->employee !== null && $actor->employee->isManagerOf($employee);
            $evaluator = $byManager ? $actor->employee : $this->evaluators->evaluatorFor($employee);

            return EmployeeEvaluation::query()->create([
                'cycle_id' => $cycle->id,
                'employee_id' => $employee->id,
                'department_id' => $employee->department_id,
                'evaluator_employee_id' => $evaluator?->id,
                'evaluated_by_administration' => $evaluator === null,
                'status' => EvaluationStatus::Draft,
            ]);
        });
    }
}
