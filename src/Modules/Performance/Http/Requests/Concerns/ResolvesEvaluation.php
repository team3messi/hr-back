<?php

declare(strict_types=1);

namespace Modules\Performance\Http\Requests\Concerns;

use Illuminate\Foundation\Http\FormRequest;
use Modules\Identity\Models\User;
use Modules\Performance\Models\EmployeeEvaluation;
use Modules\Performance\Services\EvaluationAccess;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Authorization BEFORE validation for evaluation actions: an unknown evaluation, or one the user may not even view,
 * is a 404 (nobody learns it exists); a visible one the user may not act on is a 403.
 *
 * @mixin FormRequest
 */
trait ResolvesEvaluation
{
    private ?EmployeeEvaluation $resolvedEvaluation = null;

    public function evaluation(): EmployeeEvaluation
    {
        if ($this->resolvedEvaluation instanceof EmployeeEvaluation) {
            return $this->resolvedEvaluation;
        }

        $id = $this->route('evaluation');
        $evaluation = is_string($id) ? EmployeeEvaluation::query()->with(['cycle', 'employee'])->find($id) : null;

        if ($evaluation === null) {
            throw new NotFoundHttpException;
        }

        return $this->resolvedEvaluation = $evaluation;
    }

    /** @param  callable(EvaluationAccess, User, EmployeeEvaluation): bool  $check */
    protected function allowsOnEvaluation(callable $check): bool
    {
        $user = $this->user();
        $access = app(EvaluationAccess::class);

        if (! $user instanceof User) {
            return false;
        }

        $evaluation = $this->evaluation();

        if (! $access->canView($user, $evaluation) && ! $check($access, $user, $evaluation)) {
            throw new NotFoundHttpException;
        }

        return $check($access, $user, $evaluation);
    }
}
