<?php

declare(strict_types=1);

namespace Modules\Performance\Actions;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\DepartmentReports\Services\Cycles;
use Modules\Employees\Enums\EmployeeStatus;
use Modules\Employees\Models\Employee;
use Modules\Identity\Enums\Role;
use Modules\Identity\Models\User;
use Modules\Performance\Enums\EvaluationStatus;
use Modules\Performance\Enums\PeriodType;
use Modules\Performance\Models\EmployeeEvaluation;
use Modules\Performance\Services\EvaluatorResolver;
use Modules\Performance\Services\YearFreeze;

/**
 * V41: HR or one of the employee's managers adds an employee's evaluation form for a month (this month or an earlier
 * one) without waiting for the monthly opening (M1). The form is the same draft the opening creates; filling,
 * submitting and everything after follow the usual rules (M2, M3).
 *  - added by one of the employee's managers: that manager evaluates it;
 *  - added by HR: the usual evaluator (EvaluatorResolver), or Administration when there is none;
 *  - one MONTHLY form per employee per month (V55 adds weekly and custom periods); never for the CEO or the Deputy CEO; never for a month whose year is final;
 *  - the month's cycle is created when missing (not opened: the monthly opening still runs and skips this form).
 */
final readonly class AddEvaluation
{
    /** The longest period a custom form may cover. */
    public const int MAX_CUSTOM_DAYS = 93;

    public function __construct(
        private Cycles $cycles,
        private OpenEvaluationForms $forms,
        private EvaluatorResolver $evaluators,
        private YearFreeze $freeze,
    ) {}

    /**
     * V55: `monthly` takes $year and $month; `weekly` takes $startsOn (seven days from it); `custom` takes $startsOn and
     * $endsOn (the days the evaluator chose). A weekly / custom form belongs to the month it starts in, never starts in
     * the future, and exists once per exact period; any number of different periods may be added.
     *
     * @throws ValidationException
     */
    public function handle(
        User $actor,
        Employee $employee,
        ?int $year,
        ?int $month,
        PeriodType $type = PeriodType::Monthly,
        ?string $startsOn = null,
        ?string $endsOn = null,
    ): EmployeeEvaluation {
        $start = null;
        $end = null;

        if ($type === PeriodType::Monthly) {
            $first = now()->setDate((int) $year, (int) $month, 1)->startOfDay();

            if ($first->greaterThan(now()->startOfMonth())) {
                throw ValidationException::withMessages(['month' => __('performance.add_future_month')]);
            }

            $last = $first->copy()->endOfMonth();
        } else {
            $start = CarbonImmutable::parse((string) $startsOn)->startOfDay();
            $end = $type === PeriodType::Weekly ? $start->addDays(6) : CarbonImmutable::parse((string) $endsOn)->startOfDay();

            if ($start->greaterThan(now()->startOfDay())) {
                throw ValidationException::withMessages(['starts_on' => __('performance.add_future_period')]);
            }

            if ($end->lessThan($start) || $start->diffInDays($end) >= self::MAX_CUSTOM_DAYS) {
                throw ValidationException::withMessages(['ends_on' => __('performance.add_period_length', ['days' => self::MAX_CUSTOM_DAYS])]);
            }

            $year = $start->year;
            $month = $start->month;
            $first = $start;
            $last = $end;
        }

        $year = (int) $year;
        $month = (int) $month;

        if ($this->freeze->isFrozen($year)) {
            throw ValidationException::withMessages(['year' => __('performance.add_year_frozen', ['year' => $year])]);
        }

        if ($employee->status !== EmployeeStatus::Active || $employee->hire_date->toDateString() > $last->toDateString()) {
            throw ValidationException::withMessages(['employee' => __('performance.add_not_evaluable')]);
        }

        $isExecutive = User::query()->where('employee_id', $employee->id)
            ->role([Role::Ceo->value, Role::DeputyCeo->value])->exists();

        if ($isExecutive) {
            throw ValidationException::withMessages(['employee' => __('performance.add_executive')]);
        }

        return DB::transaction(function () use ($actor, $employee, $year, $month, $type, $start, $end): EmployeeEvaluation {
            $cycle = $this->cycles->forMonth($year, $month);
            $this->forms->freezeCriteria($cycle);

            if ($cycle->criteria_snapshot === null || $cycle->criteria_snapshot === []) {
                throw ValidationException::withMessages(['month' => __('performance.add_no_criteria')]);
            }

            // Serializes additions for this employee, so the same period cannot be added twice at once.
            Employee::query()->whereKey($employee->id)->lockForUpdate()->first();

            $exists = $start === null
                ? EmployeeEvaluation::query()->monthly()->where('cycle_id', $cycle->id)->where('employee_id', $employee->id)->exists()
                : EmployeeEvaluation::query()->where('employee_id', $employee->id)->where('period_type', '<>', PeriodType::Monthly->value)
                    ->whereDate('period_start', $start->toDateString())->whereDate('period_end', $end->toDateString())->exists();

            if ($exists) {
                throw $start === null
                    ? ValidationException::withMessages(['month' => __('performance.add_already_exists')])
                    : ValidationException::withMessages(['starts_on' => __('performance.add_period_exists')]);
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
                'period_type' => $type,
                'period_start' => $start?->toDateString(),
                'period_end' => $end?->toDateString(),
            ]);
        });
    }
}
