<?php

declare(strict_types=1);

namespace Modules\Performance\Actions;

use Modules\Performance\Models\EvaluationCriterion;

/** M4: create or edit a criterion (performance.manage, audited). Open cycles keep their snapshot; future ones use this. */
final class SaveEvaluationCriterion
{
    /** @param  array{code?: string, name_ar?: string, name_en?: string|null, position?: int, is_active?: bool}  $data */
    public function handle(?EvaluationCriterion $criterion, array $data): EvaluationCriterion
    {
        $criterion ??= new EvaluationCriterion;
        $criterion->fill($data)->save();

        // A new row gets its DB defaults (e.g. is_active) only in the table: reload so the answer shows what is stored.
        if ($criterion->wasRecentlyCreated) {
            $criterion->refresh();
        }

        return $criterion;
    }
}
