<?php

declare(strict_types=1);

namespace Modules\Performance\Services;

use Modules\Identity\Models\User;
use Modules\Performance\Actions\CommentOnEvaluation;
use Modules\Performance\Enums\EvaluationStatus;
use Modules\Performance\Models\EmployeeEvaluation;

/**
 * F3 flags of an evaluation: each is the same EvaluationAccess check its endpoint authorizes
 * with, plus the record-state rule the action enforces (status, complete grades, comment window, frozen year). A target
 * chosen in the body (reassign) is checked by the endpoint (M-3). The year freeze is read once per year per request.
 */
final class EvaluationAbilities
{
    /** @var array<int, bool> */
    private array $frozen = [];

    public function __construct(
        private readonly EvaluationAccess $access,
        private readonly YearFreeze $freeze,
        private readonly CommentOnEvaluation $comments,
    ) {}

    /** @return array{scores: bool, submit: bool, exclude: bool, reopen: bool, reassign: bool, acknowledge: bool, comment: bool, hr_response: bool} */
    public function for(User $viewer, EmployeeEvaluation $evaluation): array
    {
        $status = $evaluation->status;
        $draft = $status === EvaluationStatus::Draft;
        $evaluate = $draft && $this->access->canEvaluate($viewer, $evaluation);
        $manage = $this->access->canManage($viewer, $evaluation);
        $own = $viewer->is_active && $this->access->isOwn($viewer, $evaluation);

        return [
            'scores' => $evaluate,
            'submit' => $evaluate && $this->isFullyGraded($evaluation),
            'exclude' => $draft && $this->access->isEvaluator($viewer, $evaluation),
            'reopen' => $manage && in_array($status, [EvaluationStatus::Submitted, EvaluationStatus::Excluded], true)
                && ! $this->isFrozen($evaluation->cycle->year),
            'reassign' => $manage && $draft,
            'acknowledge' => $own && $status === EvaluationStatus::Submitted,
            'comment' => $own && in_array($status, [EvaluationStatus::Submitted, EvaluationStatus::Acknowledged], true)
                && $evaluation->commented_at === null && $evaluation->submitted_at !== null
                && now()->toDateString() <= $this->comments->deadline($evaluation),
            'hr_response' => $evaluation->commented_at !== null && $evaluation->hr_responded_at === null
                && $this->access->canRespond($viewer, $evaluation),
        ];
    }

    private function isFullyGraded(EmployeeEvaluation $evaluation): bool
    {
        $graded = $evaluation->scores->pluck('criterion_id')->all();

        return array_diff($evaluation->cycle->criterionIds(), $graded) === [];
    }

    private function isFrozen(int $year): bool
    {
        return $this->frozen[$year] ??= $this->freeze->isFrozen($year);
    }
}
