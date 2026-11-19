<?php

declare(strict_types=1);

namespace Modules\Performance\Services;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;
use Modules\Performance\Enums\EvaluationStatus;
use Modules\Performance\Models\EmployeeEvaluation;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** Re-reads an evaluation under a row lock (inside the caller's transaction) and checks its state. */
final class EvaluationLock
{
    public function lock(EmployeeEvaluation $evaluation): EmployeeEvaluation
    {
        return EmployeeEvaluation::query()->with(['cycle', 'employee'])->lockForUpdate()->find($evaluation->id)
            ?? throw new NotFoundHttpException;
    }

    public function authorize(bool $allowed): void
    {
        if (! $allowed) {
            throw new AuthorizationException(__('performance.not_allowed'));
        }
    }

    public function requireStatus(EmployeeEvaluation $evaluation, EvaluationStatus ...$statuses): void
    {
        if (! in_array($evaluation->status, $statuses, true)) {
            throw ValidationException::withMessages(['evaluation' => __('performance.wrong_status', ['status' => $evaluation->status->value])]);
        }
    }
}
