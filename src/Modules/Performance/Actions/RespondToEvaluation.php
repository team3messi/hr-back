<?php

declare(strict_types=1);

namespace Modules\Performance\Actions;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Identity\Models\User;
use Modules\Performance\Events\EvaluationResponded;
use Modules\Performance\Models\EmployeeEvaluation;
use Modules\Performance\Services\EvaluationAccess;
use Modules\Performance\Services\EvaluationLock;

/**
 * EV2: HR (evaluations.respond) writes a response to the employee's comment / objection, visible to the employee, the
 * manager and Admin/HR. One response; grades never change automatically.
 */
final readonly class RespondToEvaluation
{
    public function __construct(
        private EvaluationAccess $access,
        private EvaluationLock $locks,
    ) {}

    public function handle(EmployeeEvaluation $evaluation, User $hr, string $response): EmployeeEvaluation
    {
        if (trim($response) === '') {
            throw ValidationException::withMessages(['response' => __('performance.response_required')]);
        }

        return DB::transaction(function () use ($evaluation, $hr, $response): EmployeeEvaluation {
            $evaluation = $this->locks->lock($evaluation);
            $this->locks->authorize($this->access->canRespond($hr, $evaluation));

            if ($evaluation->commented_at === null) {
                throw ValidationException::withMessages(['response' => __('performance.nothing_to_respond')]);
            }

            if ($evaluation->hr_responded_at !== null) {
                throw ValidationException::withMessages(['response' => __('performance.already_responded')]);
            }

            $evaluation->forceFill(['hr_response' => $response, 'hr_responded_by_user_id' => $hr->id, 'hr_responded_at' => now()])->save();
            EvaluationResponded::dispatch($evaluation->id);

            return $evaluation;
        });
    }
}
