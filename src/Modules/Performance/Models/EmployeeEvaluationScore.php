<?php

declare(strict_types=1);

namespace Modules\Performance\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Modules\Performance\Enums\Grade;

/**
 * One criterion's grade on an evaluation (EV1: 1 = weak … 10 = excellent). Not Auditable (see EmployeeEvaluation).
 *
 * @property string $id
 * @property string $evaluation_id
 * @property string $criterion_id
 * @property Grade $grade
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read EvaluationCriterion $criterion
 */
#[Fillable(['evaluation_id', 'criterion_id', 'grade'])]
final class EmployeeEvaluationScore extends Model
{
    use HasUuids;

    /** @return BelongsTo<EvaluationCriterion, $this> */
    public function criterion(): BelongsTo
    {
        return $this->belongsTo(EvaluationCriterion::class, 'criterion_id');
    }

    protected function casts(): array
    {
        return ['grade' => Grade::class];
    }
}
