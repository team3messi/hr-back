<?php

declare(strict_types=1);

namespace Modules\Performance\Services;

use Illuminate\Database\Eloquent\Builder;
use Modules\Performance\Contracts\EvaluationProgress;
use Modules\Performance\Contracts\EvaluationProgressSnapshot;
use Modules\Performance\Enums\EvaluationStatus;
use Modules\Performance\Models\EmployeeEvaluation;

/** EvaluationProgress over employee_evaluations (one query per call). */
final class EvaluationProgressService implements EvaluationProgress
{
    public function forDepartment(string $cycleId, string $departmentId): EvaluationProgressSnapshot
    {
        return $this->snapshot(EmployeeEvaluation::query()->monthly()->where('cycle_id', $cycleId)->where('department_id', $departmentId));
    }

    public function forEvaluator(string $cycleId, string $evaluatorEmployeeId): EvaluationProgressSnapshot
    {
        return $this->snapshot(EmployeeEvaluation::query()->monthly()->where('cycle_id', $cycleId)->where('evaluator_employee_id', $evaluatorEmployeeId));
    }

    public function forAdministration(string $cycleId): EvaluationProgressSnapshot
    {
        return $this->snapshot(EmployeeEvaluation::query()->monthly()->where('cycle_id', $cycleId)->whereNull('evaluator_employee_id'));
    }

    public function departmentsWithForms(string $cycleId): array
    {
        return $this->distinct('department_id', $cycleId);
    }

    public function evaluatorsWithForms(string $cycleId): array
    {
        return $this->distinct('evaluator_employee_id', $cycleId);
    }

    /** @param  Builder<EmployeeEvaluation>  $query */
    private function snapshot(Builder $query): EvaluationProgressSnapshot
    {
        $counts = $query->toBase()
            ->selectRaw('count(*) as total')
            ->selectRaw('count(*) filter (where status in (?, ?)) as submitted', [EvaluationStatus::Submitted->value, EvaluationStatus::Acknowledged->value])
            ->selectRaw('count(*) filter (where status = ?) as excluded', [EvaluationStatus::Excluded->value])
            ->first();

        return new EvaluationProgressSnapshot(
            $this->int($counts->total ?? 0),
            $this->int($counts->submitted ?? 0),
            $this->int($counts->excluded ?? 0),
        );
    }

    /** @return list<string> */
    private function distinct(string $column, string $cycleId): array
    {
        return array_values(array_filter(
            EmployeeEvaluation::query()->monthly()->where('cycle_id', $cycleId)->whereNotNull($column)->distinct()->pluck($column)->all(),
            is_string(...),
        ));
    }

    private function int(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }
}
