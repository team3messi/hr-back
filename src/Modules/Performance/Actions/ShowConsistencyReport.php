<?php

declare(strict_types=1);

namespace Modules\Performance\Actions;

use Illuminate\Support\Collection;
use Modules\Employees\Models\Employee;
use Modules\Organization\Models\Department;
use Modules\Performance\Enums\EvaluationStatus;
use Modules\Performance\Models\EmployeeEvaluation;

/**
 * M5 (performance.monitor: Administration, HR, the auditor): how seriously evaluations are done, never anyone's grades.
 *  - completion per department: forms, done (submitted / acknowledged / excluded), rate;
 *  - per evaluator (a manager, or "Administration"): forms, done, the grade distribution (1–5) over the period (null
 *    under 3 graded forms, so no individual's grades show), and the finished months where all their graded evaluations
 *    (3 or more) were identical on every criterion (a formality flag).
 */
final class ShowConsistencyReport
{
    public const int UNIFORM_MIN_EVALUATIONS = 3;

    /** @return array{year: int, month: int|null, departments: list<array<string, mixed>>, evaluators: list<array<string, mixed>>} */
    public function handle(int $year, ?int $month): array
    {
        $forms = EmployeeEvaluation::query()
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
     * @return list<array<string, mixed>>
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
     * @return list<array<string, mixed>>
     */
    private function evaluators(Collection $forms): array
    {
        $names = Employee::query()->withTrashed()->whereIn('id', $forms->pluck('evaluator_employee_id')->filter()->unique()->all())->get()->keyBy('id');

        return array_values($forms->groupBy(fn (EmployeeEvaluation $form): string => $form->evaluator_employee_id ?? 'administration')
            ->map(function (Collection $group, string $key) use ($names): array {
                $evaluator = $key === 'administration' ? null : $names->get($key);
                $graded = $group->filter(fn (EmployeeEvaluation $form): bool => in_array($form->status, [EvaluationStatus::Submitted, EvaluationStatus::Acknowledged], true));

                $distribution = array_fill_keys([1, 2, 3, 4, 5], 0);

                foreach ($graded as $form) {
                    foreach ($form->scores as $score) {
                        $distribution[$score->grade->value]++;
                    }
                }

                return [
                    'evaluator' => $evaluator === null
                        ? ['type' => 'administration', 'id' => null, 'name' => null]
                        : ['type' => 'manager', 'id' => $evaluator->id, 'name' => $evaluator->translatedName()],
                    ...$this->completion($group),
                    // Privacy (the auditor has no access to evaluations): a distribution over fewer than 3 graded forms
                    // would reveal individuals' grades, so it is withheld (null).
                    'grade_distribution' => $graded->count() >= self::UNIFORM_MIN_EVALUATIONS ? $distribution : null,
                    'uniform_months' => $this->uniformMonths($group),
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
