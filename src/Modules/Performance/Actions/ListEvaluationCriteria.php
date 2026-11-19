<?php

declare(strict_types=1);

namespace Modules\Performance\Actions;

use Illuminate\Database\Eloquent\Collection;
use Modules\Performance\Models\EvaluationCriterion;

final class ListEvaluationCriteria
{
    /** @return Collection<int, EvaluationCriterion> */
    public function handle(bool $includeInactive): Collection
    {
        return EvaluationCriterion::query()
            ->when(! $includeInactive, fn ($query) => $query->where('is_active', true))
            ->orderBy('position')
            ->orderBy('code')
            ->get();
    }
}
