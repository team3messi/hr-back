<?php

declare(strict_types=1);

namespace Modules\Performance\Actions;

use Illuminate\Support\Collection;
use Modules\Employees\Models\Employee;
use Modules\Organization\Models\Department;
use Modules\Performance\Enums\EvaluationStatus;
use Modules\Performance\Models\EmployeeEvaluation;

/**
 * M5 (performance.monitor: HR and the Deputy CEO): how seriously evaluations are done, never anyone's grades.
 *  - completion per department: forms, done (submitted / acknowledged / excluded), rate;
 *  - per evaluator (a manager, or "Administration"): forms, done, completion rate and `uniform_grades` (G-13 / H-07:
 *    no grade distribution, no months), true when, in a finished month, all their graded evaluations
 *    (3 or more) were identical on every criterion (a formality flag).
 */
final class ShowConsistencyReport
{
    public const int UNIFORM_MIN_EVALUATIONS = 3;

    /**
     * @return array{year: int, month: int|null, departments: list<array{department: array{id: string, name: string|null}, forms: int, done: int, completion_rate: float}>, evaluators: list<array{evaluator: array{type: string, id: string|null, name: string|null}, forms: int, done: int, completion_rate: float, uniform_grades: bool}>}
     */
    public function handle(int $year, ?int $month): array
    {
        $forms = EmployeeEvaluation::query()
            ->monthly()
            ->with(['cycle', 'scores'])
            ->whereHas('cycle', fn ($query) => $query->where('year', $year)->when($month !== null, fn ($q) => $q->where('month', $month)))
            ->get();

        return [
            'year' => $year,
            'month' => $month,
            'departments' => $this->departments($forms),
            'evaluators' => $this->evaluators($forms),
        ];
    }

    /**
     * @param  Collection<int, EmployeeEvaluation>  $forms
     * @return list<array{department: array{id: string, name: string|null}, forms: int, done: int, completion_rate: float}>
     */
    private function departments(Collection $forms): array
    {
        $names = Department::query()->whereIn('id', $forms->pluck('department_id')->unique()->all())->get()->keyBy('id');

        return array_values($forms->groupBy('department_id')->map(fn (Collection $group, string $departmentId): array => [
            'department' => ['id' => $departmentId, 'name' => $names->get($departmentId)?->name],
            ...$this->completion($group),
        ])->sortBy('department.name')->values()->all());
    }

    /**
     * @param  Collection<int, EmployeeEvaluation>  $forms
     * @return list<array{evaluator: array{type: string, id: string|null, name: string|null}, forms: int, done: int, completion_rate: float, uniform_grades: bool}>
     */
    private function evaluators(Collection $forms): array
    {
        $names = Employee::query()->withTrashed()->whereIn('id', $forms->pluck('evaluator_employee_id')->filter()->unique()->all())->get()->keyBy('id');

        return array_values($forms->groupBy(fn (EmployeeEvaluation $form): string => $form->evaluator_employee_id ?? 'administration')
            ->map(function (Collection $group, string $key) use ($names): array {
                $evaluator = $key === 'administration' ? null : $names->get($key);

                return [
                    'evaluator' => $evaluator === null
                        ? ['type' => 'administration', 'id' => null, 'name' => null]
                        : ['type' => 'manager', 'id' => $evaluator->id, 'name' => $evaluator->translatedName()],
                    ...$this->completion($group),
                    // G-13 / H-07: per evaluator only completion and a uniform-grades FLAG; no grade distribution and
                    // no month list (with employees.view_all they let a reader deduce individual grades).
                    'uniform_grades' => $this->uniformMonths($group) !== [],
                ];
            })->values()->all());
    }

    /**
     * @param  Collection<int, EmployeeEvaluation>  $forms
     * @return array{forms: int, done: int, completion_rate: float}
     */
    private function completion(Collection $forms): array
    {
        $done = $forms->filter(fn (EmployeeEvaluation $form): bool => $form->status->isDone())->count();

        return ['forms' => $forms->count(), 'done' => $done, 'completion_rate' => $forms->isEmpty() ? 0.0 : round($done / $forms->count(), 4)];
    }

    /**
     * Months (1–12) where the evaluator has finished (no draft left) and every graded evaluation (3 or more) had the
     * same grade per criterion. Excluded forms are ignored.
     *
     * @param  Collection<int, EmployeeEvaluation>  $group  all of the evaluator's forms
     * @return list<int>
     */
    private function uniformMonths(Collection $group): array
    {
        $months = [];

        foreach ($group->groupBy(fn (EmployeeEvaluation $form): int => $form->cycle->month) as $all) {
            if ($all->contains(fn (EmployeeEvaluation $form): bool => $form->status === EvaluationStatus::Draft)) {
                continue;
            }

            $forms = $all->filter(fn (EmployeeEvaluation $form): bool => $form->status !== EvaluationStatus::Excluded);

            if ($forms->count() < self::UNIFORM_MIN_EVALUATIONS) {
                continue;
            }

            $signatures = $forms->map(fn (EmployeeEvaluation $form): string => $form->scores
                ->sortBy('criterion_id')
                ->map(fn ($score): string => $score->criterion_id.':'.$score->grade->value)
                ->implode('|'))->unique();

            $first = $forms->first();

            if ($signatures->count() === 1 && $first instanceof EmployeeEvaluation) {
                $months[] = $first->cycle->month;
            }
        }

        sort($months);

        return $months;
    }
}
