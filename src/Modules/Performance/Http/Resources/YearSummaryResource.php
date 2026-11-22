<?php

declare(strict_types=1);

namespace Modules\Performance\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Performance\Enums\Grade;
use Modules\Performance\Models\AnnualEvaluationSummary;

/**
 * The year-end summary (M6): per criterion the average and its word; overall the same. Frozen once locked.
 *
 * @mixin AnnualEvaluationSummary
 */
final class YearSummaryResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $english = app()->getLocale() === 'en';

        return [
            'employee_id' => $this->employee_id,
            'year' => $this->year,
            'months_evaluated' => $this->months_evaluated,
            /** @var list<array{criterion_id: string, code: string, name: string, average: float, grade: int, grade_label: string}> */
            'criteria' => array_map(fn (array $c): array => [
                'criterion_id' => $c['criterion_id'],
                'code' => $c['code'],
                'name' => $english && ($c['name_en'] ?? '') !== '' ? $c['name_en'] : $c['name_ar'],
                'average' => $c['average'],
                'grade' => $c['grade'],
                'grade_label' => Grade::from($c['grade'])->label(),
            ], $this->criteria_averages),
            'overall_average' => $this->overall_average === null ? null : (float) $this->overall_average,
            'overall_grade' => $this->overall_grade,
            'overall_grade_label' => $this->overall_grade === null ? null : Grade::from($this->overall_grade)->label(),
            'generated_at' => $this->generated_at->toIso8601String(),
            /** Frozen after December's cycle. */
            'is_final' => $this->locked_at !== null,
        ];
    }
}
