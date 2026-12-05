<?php

declare(strict_types=1);

namespace Modules\Performance\Actions;

use Illuminate\Support\Facades\DB;
use Modules\Performance\Enums\EvaluationStatus;
use Modules\Performance\Enums\Grade;
use Modules\Performance\Models\AnnualEvaluationSummary;
use Modules\Performance\Models\EmployeeEvaluation;
use Modules\Performance\Services\YearFreeze;

/**
 * M6: the automatic year-end summary, called by DepartmentReports' job (re-runnable). For each employee with at least
 * one submitted / acknowledged evaluation in the year: the average per criterion (over the months that graded it),
 * its grade (rounded to the nearest whole grade, .5 up), the overall average (mean of the criteria averages) and
 * grade, and the number of evaluated months. Excluded forms don't count. Once the year is frozen (YearFreeze:
 * December's cycle complete, or 31 January at the latest) the summaries are locked (locked_at) and never rewritten. An unfrozen summary left without any graded
 * form is deleted.
 */
final readonly class GenerateYearEndSummaries
{
    public function __construct(private YearFreeze $freeze) {}

    /** @return int summaries written (0 when the year is already frozen) */
    public function handle(int $year): int
    {
        return DB::transaction(function () use ($year): int {
            $freeze = $this->freeze->isFrozen($year);
            $written = 0;

            $evaluations = EmployeeEvaluation::query()
                ->monthly()
                ->with(['scores', 'cycle'])
                ->whereHas('cycle', fn ($query) => $query->where('year', $year))
                ->whereIn('status', [EvaluationStatus::Submitted->value, EvaluationStatus::Acknowledged->value])
                ->get()
                ->groupBy('employee_id');

            foreach ($evaluations as $employeeId => $forms) {
                $existing = AnnualEvaluationSummary::query()->where('employee_id', $employeeId)->where('year', $year)->lockForUpdate()->first();

                if ($existing?->locked_at !== null) {
                    continue;
                }

                $criteria = [];
                $names = [];

                foreach ($forms->sortBy(fn (EmployeeEvaluation $form) => $form->cycle->month) as $form) {
                    foreach ($form->cycle->criteria_snapshot ?? [] as $criterion) {
                        $names[$criterion['id']] = $criterion;
                    }

                    foreach ($form->scores as $score) {
                        $criteria[$score->criterion_id]['id'] = $score->criterion_id;
                        $criteria[$score->criterion_id]['grades'][] = $score->grade->value;
                    }
                }

                $averages = [];

                $exact = [];

                foreach ($criteria as ['id' => $criterionId, 'grades' => $grades]) {
                    $average = array_sum($grades) / count($grades);
                    $exact[] = $average;
                    $averages[] = [
                        'criterion_id' => $criterionId,
                        'code' => $names[$criterionId]['code'] ?? '',
                        'name_ar' => $names[$criterionId]['name_ar'] ?? '',
                        'name_en' => $names[$criterionId]['name_en'] ?? null,
                        'average' => round($average, 2),
                        'grade' => Grade::ofAverage($average)->value,
                    ];
                }

                // The overall grade comes from the unrounded averages (rounding twice could cross a .5 boundary).
                $overall = $exact === [] ? null : array_sum($exact) / count($exact);

                AnnualEvaluationSummary::query()->updateOrCreate(
                    ['employee_id' => $employeeId, 'year' => $year],
                    [
                        'criteria_averages' => $averages,
                        'overall_average' => $overall === null ? null : number_format($overall, 2, '.', ''),
                        'overall_grade' => $overall === null ? null : Grade::ofAverage($overall)->value,
                        'months_evaluated' => $forms->count(),
                        'generated_at' => now(),
                        'locked_at' => $freeze ? now() : null,
                    ],
                );
                $written++;
            }

            // An unfrozen summary whose forms were all reopened (or excluded) since is stale: removed.
            AnnualEvaluationSummary::query()->where('year', $year)->whereNull('locked_at')
                ->whereNotIn('employee_id', $evaluations->keys()->all())
                ->delete();

            return $written;
        });
    }
}
