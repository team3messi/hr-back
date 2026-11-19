<?php

declare(strict_types=1);

namespace Modules\Performance\Actions;

use Illuminate\Support\Facades\DB;
use Modules\Identity\Models\User;
use Modules\Performance\Enums\EvaluationStatus;
use Modules\Performance\Events\EvaluationAcknowledged;
use Modules\Performance\Models\EmployeeEvaluation;
use Modules\Performance\Services\EvaluationAccess;
use Modules\Performance\Services\EvaluationLock;

/** M3: the employee acknowledges their submitted evaluation (never automatic). Final: it can't be reopened afterwards. */
final readonly class AcknowledgeEvaluation
{
    public function __construct(
        private EvaluationAccess $access,
        private EvaluationLock $locks,
    ) {}

    public function handle(EmployeeEvaluation $evaluation, User $employee): EmployeeEvaluation
    {
        return DB::transaction(function () use ($evaluation, $employee): EmployeeEvaluation {
            $evaluation = $this->locks->lock($evaluation);
            $this->locks->authorize($this->access->isOwn($employee, $evaluation));
            $this->locks->requireStatus($evaluation, EvaluationStatus::Submitted);

            $evaluation->forceFill(['status' => EvaluationStatus::Acknowledged, 'acknowledged_at' => now()])->save();
            EvaluationAcknowledged::dispatch($evaluation->id);

            return $evaluation;
        });
    }
}
