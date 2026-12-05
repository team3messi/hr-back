<?php

declare(strict_types=1);

namespace Modules\Performance\Actions;

use Illuminate\Support\Facades\DB;
use Modules\Employees\Enums\EmployeeStatus;
use Modules\Employees\Models\Employee;
use Modules\Identity\Enums\Role;
use Modules\Identity\Models\User;
use Modules\Performance\Enums\EvaluationStatus;
use Modules\Performance\Models\EmployeeEvaluation;
use Modules\Performance\Models\EvaluationCriterion;
use Modules\Performance\Models\PerformanceCycle;
use Modules\Performance\Services\EvaluatorResolver;

/**
 * Opens month M's evaluation forms (M1/M2), called by the open-cycle job on the 1st of M+1. Idempotent.
 *  - freezes the active criteria into the cycle (M4) if not done yet;
 *  - one draft form per employee active on M's last day (not terminated on or before it) and hired by the 15th of M,
 *    in the department they're in, with the evaluator from EvaluatorResolver (null = Administration);
 *  - never for the CEO or the Deputy CEO (owner, 2026-11-24): holders of those roles receive no monthly form.
 *
 * @see EvaluatorResolver
 */
final readonly class OpenEvaluationForms
{
    public function __construct(private EvaluatorResolver $evaluators) {}

    /** @return array{created: int, skipped: int} */
    public function handle(PerformanceCycle $cycle): array
    {
        return DB::transaction(function () use ($cycle): array {
            $cycle = PerformanceCycle::query()->lockForUpdate()->findOrFail($cycle->id);

            $this->freezeCriteria($cycle);

            if ($cycle->opened_at === null) {
                $cycle->forceFill(['opened_at' => now()])->save();
            }

            $lastDay = $cycle->lastDay();
            $hiredBy = $lastDay->copy()->day(15)->toDateString();
            $existing = EmployeeEvaluation::query()->monthly()->where('cycle_id', $cycle->id)->pluck('employee_id')->flip();
            $executives = User::query()->role([Role::Ceo->value, Role::DeputyCeo->value])->whereNotNull('employee_id')->pluck('employee_id');
            $counts = ['created' => 0, 'skipped' => 0];

            $employees = Employee::query()
                ->with(['department.manager', 'department.parent'])
                ->whereDate('hire_date', '<=', $hiredBy)
                ->whereNotIn('id', $executives)
                ->where(fn ($query) => $query
                    ->where('status', EmployeeStatus::Active->value)
                    ->orWhereDate('terminated_at', '>', $lastDay->toDateString()))
                ->orderBy('employee_number')
                ->get();

            foreach ($employees as $employee) {
                if ($existing->has($employee->id)) {
                    $counts['skipped']++;

                    continue;
                }

                $evaluator = $this->evaluators->evaluatorFor($employee);

                EmployeeEvaluation::query()->create([
                    'cycle_id' => $cycle->id,
                    'employee_id' => $employee->id,
                    'department_id' => $employee->department_id,
                    'evaluator_employee_id' => $evaluator?->id,
                    'evaluated_by_administration' => $evaluator === null,
                    'status' => EvaluationStatus::Draft,
                ]);
                $counts['created']++;
            }

            return $counts;
        });
    }

    /** M4: freezes the active criteria into the cycle once (also used by AddEvaluation, V41). */
    public function freezeCriteria(PerformanceCycle $cycle): void
    {
        if ($cycle->criteria_snapshot === null || $cycle->criteria_snapshot === []) {
            $cycle->forceFill(['criteria_snapshot' => $this->criteriaSnapshot()])->save();
        }
    }

    /** @return list<array{id: string, code: string, name_ar: string, name_en: string|null, position: int}> */
    private function criteriaSnapshot(): array
    {
        return array_values(EvaluationCriterion::query()
            ->where('is_active', true)
            ->orderBy('position')
            ->orderBy('code')
            ->get()
            ->map(fn (EvaluationCriterion $criterion): array => [
                'id' => $criterion->id,
                'code' => $criterion->code,
                'name_ar' => $criterion->name_ar,
                'name_en' => $criterion->name_en,
                'position' => $criterion->position,
            ])
            ->all());
    }
}
