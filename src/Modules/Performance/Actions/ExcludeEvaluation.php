<?php

declare(strict_types=1);

namespace Modules\Performance\Actions;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Identity\Models\User;
use Modules\Performance\Enums\EvaluationStatus;
use Modules\Performance\Events\EvaluationSubmitted;
use Modules\Performance\Models\EmployeeEvaluation;
use Modules\Performance\Services\EvaluationAccess;
use Modules\Performance\Services\EvaluationLock;

/** M2: the evaluator leaves a draft out (e.g. a full-month leave) with a reason; it counts as done, not in the summary. */
final readonly class ExcludeEvaluation
{
    public function __construct(
        private EvaluationAccess $access,
        private EvaluationLock $locks,
    ) {}

    public function handle(EmployeeEvaluation $evaluation, User $evaluator, string $reason): EmployeeEvaluation
    {
        if (trim($reason) === '') {
            throw ValidationException::withMessages(['reason' => __('performance.reason_required')]);
        }

        return DB::transaction(function () use ($evaluation, $evaluator, $reason): EmployeeEvaluation {
            $evaluation = $this->locks->lock($evaluation);
            $this->locks->authorize($this->access->canEvaluate($evaluator, $evaluation));
            $this->locks->requireStatus($evaluation, EvaluationStatus::Draft);

            $evaluation->forceFill([
                'status' => EvaluationStatus::Excluded,
                'exclusion_reason' => $reason,
                'submitted_by_user_id' => $evaluator->id,
                'submitted_at' => now(),
            ])->save();

            EvaluationSubmitted::dispatch($evaluation->id, $evaluation->cycle_id, $evaluation->department_id, $evaluation->evaluator_employee_id);

            return $evaluation;
        });
    }
}
