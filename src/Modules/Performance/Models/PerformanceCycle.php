<?php

declare(strict_types=1);

namespace Modules\Performance\Models;

use Database\Factories\PerformanceCycleFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * The monthly evaluation cycle of month M (opened on the 1st of M+1). Created by the open-cycle job (DepartmentReports);
 * its forms and the criteria snapshot come from Performance (OpenEvaluationForms).
 *
 * @property string $id
 * @property int $year
 * @property int $month
 * @property Carbon|null $opened_at
 * @property Carbon $deadline_on
 * @property Carbon $escalation_on
 * @property Carbon|null $month_end_alerted_at
 * @property Carbon|null $escalated_at
 * @property list<array{id: string, code: string, name_ar: string, name_en: string|null, position: int}>|null $criteria_snapshot filled when the forms open
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable(['year', 'month', 'opened_at', 'deadline_on', 'escalation_on', 'month_end_alerted_at', 'escalated_at', 'criteria_snapshot'])]
#[UseFactory(PerformanceCycleFactory::class)]
final class PerformanceCycle extends Model
{
    /** @use HasFactory<PerformanceCycleFactory> */
    use HasFactory;

    use HasUuids;

    /** @return HasMany<EmployeeEvaluation, $this> */
    public function evaluations(): HasMany
    {
        return $this->hasMany(EmployeeEvaluation::class, 'cycle_id');
    }

    /** The month's last day (Y-m-d). */
    public function lastDay(): Carbon
    {
        return Carbon::create($this->year, $this->month, 1)?->endOfMonth()->startOfDay() ?? now()->startOfDay();
    }

    /** @return list<string> the criteria ids frozen for this cycle, in order */
    public function criterionIds(): array
    {
        return array_map(fn (array $criterion): string => $criterion['id'], $this->criteria_snapshot ?? []);
    }

    protected function casts(): array
    {
        return [
            'year' => 'integer',
            'month' => 'integer',
            'opened_at' => 'datetime',
            'deadline_on' => 'date',
            'escalation_on' => 'date',
            'month_end_alerted_at' => 'datetime',
            'escalated_at' => 'datetime',
            'criteria_snapshot' => 'array',
        ];
    }
}
