<?php

declare(strict_types=1);

namespace Modules\Performance\Actions;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Identity\Models\User;
use Modules\Performance\Enums\EvaluationStatus;
use Modules\Performance\Enums\Grade;
use Modules\Performance\Models\EmployeeEvaluation;
use Modules\Performance\Services\EvaluationAccess;
use Modules\Performance\Services\EvaluationLock;

/** The evaluator saves grades on a draft (partial saves allowed; submit needs every criterion of the cycle). */
final readonly class SaveEvaluationScores
{
    public function __construct(
        private EvaluationAccess $access,
        private EvaluationLock $locks,
    ) {}

    /** @param  array<string, Grade>  $grades  criterion id => grade */
    public function handle(EmployeeEvaluation $evaluation, User $evaluator, array $grades): EmployeeEvaluation
    {
        return DB::transaction(function () use ($evaluation, $evaluator, $grades): EmployeeEvaluation {
            $evaluation = $this->locks->lock($evaluation);
            $this->locks->authorize($this->access->canEvaluate($evaluator, $evaluation));
            $this->locks->requireStatus($evaluation, EvaluationStatus::Draft);

            $allowed = $evaluation->cycle->criterionIds();

            foreach (array_keys($grades) as $index => $criterionId) {
                if (! in_array($criterionId, $allowed, true)) {
                    throw ValidationException::withMessages(["scores.{$index}.criterion_id" => __('performance.unknown_criterion')]);
                }
            }

            foreach ($grades as $criterionId => $grade) {
                $evaluation->scores()->updateOrCreate(['criterion_id' => $criterionId], ['grade' => $grade]);
            }

            return $evaluation->load('scores');
        });
    }
}
