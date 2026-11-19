<?php

declare(strict_types=1);

namespace Modules\Performance\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Modules\Employees\Models\Employee;

/**
 * The automatic year-end summary (M6): the average per criterion over the year's non-excluded submitted evaluations,
 * shown as a word + number; frozen (locked_at) once December's cycle is past its escalation day.
 *
 * @property string $id
 * @property string $employee_id
 * @property int $year
 * @property list<array{criterion_id: string, code: string, name_ar: string, name_en: string|null, average: float, grade: int}> $criteria_averages
 * @property string|null $overall_average decimal(4,2)
 * @property int|null $overall_grade
 * @property int $months_evaluated
 * @property Carbon $generated_at
 * @property Carbon|null $locked_at
 * @property-read Employee $employee
 */
#[Fillable(['employee_id', 'year', 'criteria_averages', 'overall_average', 'overall_grade', 'months_evaluated', 'generated_at', 'locked_at'])]
final class AnnualEvaluationSummary extends Model
{
    use HasUuids;

    /** @return BelongsTo<Employee, $this> */
    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class)->withTrashed();
    }

    protected function casts(): array
    {
        return [
            'year' => 'integer',
            'criteria_averages' => 'array',
            'overall_grade' => 'integer',
            'months_evaluated' => 'integer',
            'generated_at' => 'datetime',
            'locked_at' => 'datetime',
        ];
    }
}
