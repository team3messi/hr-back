<?php

declare(strict_types=1);

namespace Modules\Performance\Actions;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Identity\Models\User;
use Modules\Performance\Enums\EvaluationStatus;
use Modules\Performance\Events\EvaluationReopened;
use Modules\Performance\Models\EmployeeEvaluation;
use Modules\Performance\Services\EvaluationAccess;
use Modules\Performance\Services\EvaluationLock;
use Modules\Performance\Services\YearFreeze;
use Modules\Shared\Enums\AuditAction;
use Modules\Shared\Services\AuditLogger;

/**
 * M3: HR (performance.manage; Administration & HR are one role since V1) reopens a submitted or excluded form with a reason, until the employee has
 * acknowledged it and never once its year is frozen (YearFreeze). Grades are kept for the evaluator to change. The
 * employee's comment / objection and HR's response move to comment_history (owner decision) and are cleared, so the
 * employee gets a fresh comment window from the resubmission. Audited with ids, statuses and the reason only.
 */
final readonly class ReopenEvaluation
{
    public function __construct(
        private EvaluationAccess $access,
        private EvaluationLock $locks,
        private AuditLogger $audit,
        private YearFreeze $freeze,
    ) {}

    public function handle(EmployeeEvaluation $evaluation, User $actor, string $reason): EmployeeEvaluation
    {
        if (trim($reason) === '') {
            throw ValidationException::withMessages(['reason' => __('performance.reason_required')]);
        }

        return DB::transaction(function () use ($evaluation, $actor, $reason): EmployeeEvaluation {
            $evaluation = $this->locks->lock($evaluation);
            $this->locks->authorize($this->access->canManage($actor, $evaluation));
            $this->locks->requireStatus($evaluation, EvaluationStatus::Submitted, EvaluationStatus::Excluded);

            if ($this->freeze->isFrozen($evaluation->cycle->year)) {
                throw ValidationException::withMessages(['evaluation' => __('performance.year_frozen', ['year' => $evaluation->cycle->year])]);
            }

            $from = $evaluation->status;
            $history = $evaluation->comment_history ?? [];

            if ($evaluation->commented_at !== null) {
                $history[] = [
                    'comment' => $evaluation->employee_comment,
                    'is_objection' => $evaluation->is_objection,
                    'commented_at' => $evaluation->commented_at->toIso8601String(),
                    'hr_response' => $evaluation->hr_response,
                    'hr_responded_by_user_id' => $evaluation->hr_responded_by_user_id,
                    'hr_responded_at' => $evaluation->hr_responded_at?->toIso8601String(),
                    'reopened_at' => now()->toIso8601String(),
                ];
            }

            $evaluation->forceFill([
                'comment_history' => $history === [] ? null : $history,
                'employee_comment' => null,
                'is_objection' => false,
                'commented_at' => null,
                'hr_response' => null,
                'hr_responded_by_user_id' => null,
                'hr_responded_at' => null,
                'status' => EvaluationStatus::Draft,
                'exclusion_reason' => null,
                'attendance_snapshot' => null,
                'submitted_by_user_id' => null,
                'submitted_at' => null,
                'acknowledgment_reminded_at' => null,
                'reopened_at' => now(),
                'reopened_by_user_id' => $actor->id,
                'reopen_reason' => $reason,
            ])->save();

            $this->audit->record(AuditAction::Updated, $evaluation, ['status' => $from->value], ['status' => EvaluationStatus::Draft->value], [
                'operation' => 'evaluation_reopened',
                'reason' => $reason,
            ], $actor->id);

            EvaluationReopened::dispatch($evaluation->id, $evaluation->cycle_id, $evaluation->department_id, $evaluation->evaluator_employee_id);

            return $evaluation;
        });
    }
}
