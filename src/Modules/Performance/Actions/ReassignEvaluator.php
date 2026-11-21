<?php

declare(strict_types=1);

namespace Modules\Performance\Actions;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Employees\Models\Employee;
use Modules\Identity\Enums\Role;
use Modules\Identity\Models\User;
use Modules\Performance\Enums\EvaluationStatus;
use Modules\Performance\Models\EmployeeEvaluation;
use Modules\Performance\Services\EvaluationAccess;
use Modules\Performance\Services\EvaluationLock;
use Modules\Shared\Enums\AuditAction;
use Modules\Shared\Services\AuditLogger;

/**
 * M2: HR (performance.manage) reassigns a draft form to another evaluator (e.g. the manager is absent): one of the
 * employee's managers up the tree, or an HR member; never the employee (G-12 / H-08). The new evaluator is an
 * active employee other than the evaluated one. Audited (ids only).
 */
final readonly class ReassignEvaluator
{
    public function __construct(
        private EvaluationAccess $access,
        private EvaluationLock $locks,
        private AuditLogger $audit,
    ) {}

    public function handle(EmployeeEvaluation $evaluation, User $actor, Employee $evaluator): EmployeeEvaluation
    {
        return DB::transaction(function () use ($evaluation, $actor, $evaluator): EmployeeEvaluation {
            $evaluation = $this->locks->lock($evaluation);
            $this->locks->authorize($this->access->canManage($actor, $evaluation));
            $this->locks->requireStatus($evaluation, EvaluationStatus::Draft);

            // G-12 / H-08: only one of the employee's managers up the tree, or HR; never the employee themselves.
            $evaluatorUser = $evaluator->user;
            $eligible = ($evaluator->isManagerOf($evaluation->employee))
                || ($evaluatorUser !== null && $evaluatorUser->is_active && $evaluatorUser->hasRole(Role::Hr->value));

            if (! $evaluator->isActive() || $evaluator->id === $evaluation->employee_id || ! $eligible) {
                throw ValidationException::withMessages(['evaluator_employee_id' => __('performance.evaluator_invalid')]);
            }

            $from = $evaluation->evaluator_employee_id;
            $evaluation->forceFill(['evaluator_employee_id' => $evaluator->id, 'evaluated_by_administration' => false])->save();

            $this->audit->record(AuditAction::Updated, $evaluation, ['evaluator_employee_id' => $from], ['evaluator_employee_id' => $evaluator->id], [
                'operation' => 'evaluator_reassigned',
            ], $actor->id);

            return $evaluation;
        });
    }
}
