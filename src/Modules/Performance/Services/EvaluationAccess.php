<?php

declare(strict_types=1);

namespace Modules\Performance\Services;

use Illuminate\Database\Eloquent\Builder;
use Modules\Identity\Enums\Permission;
use Modules\Identity\Models\User;
use Modules\Performance\Enums\EvaluationStatus;
use Modules\Performance\Models\EmployeeEvaluation;

/**
 * Who sees and who acts on an evaluation (M2, M3). Visibility: ONLY the employee (once submitted), their manager(s)
 * (the evaluator and any current manager above them) and Admin/HR (evaluations.view_all). The CEO role gives nothing.
 *  - fill / submit / exclude a draft: the evaluator; a form evaluated by Administration: performance.manage. Never
 *    one's own form;
 *  - reopen / reassign: performance.manage (never one's own form);
 *  - acknowledge / comment: the employee; HR response: evaluations.respond.
 */
final class EvaluationAccess
{
    public function canView(User $user, EmployeeEvaluation $evaluation): bool
    {
        if (! $user->is_active) {
            return false;
        }

        if ($this->isOwn($user, $evaluation)) {
            return in_array($evaluation->status, [EvaluationStatus::Submitted, EvaluationStatus::Acknowledged], true);
        }

        if ($user->can(Permission::EvaluationsViewAll->value)) {
            return true;
        }

        if ($evaluation->evaluated_by_administration && $user->can(Permission::PerformanceManage->value)) {
            return true;
        }

        $employee = $user->employee;

        return $employee !== null
            && ($employee->id === $evaluation->evaluator_employee_id || $employee->isManagerOf($evaluation->employee));
    }

    public function canEvaluate(User $user, EmployeeEvaluation $evaluation): bool
    {
        if (! $user->is_active || $this->isOwn($user, $evaluation)) {
            return false;
        }

        return $evaluation->evaluated_by_administration
            ? $user->can(Permission::PerformanceManage->value)
            : $user->employee_id !== null && $user->employee_id === $evaluation->evaluator_employee_id;
    }

    public function canManage(User $user, EmployeeEvaluation $evaluation): bool
    {
        return $user->is_active && ! $this->isOwn($user, $evaluation) && $user->can(Permission::PerformanceManage->value);
    }

    public function canRespond(User $user, EmployeeEvaluation $evaluation): bool
    {
        return $user->is_active && ! $this->isOwn($user, $evaluation) && $user->can(Permission::EvaluationsRespond->value);
    }

    public function isOwn(User $user, EmployeeEvaluation $evaluation): bool
    {
        return $user->employee_id !== null && $user->employee_id === $evaluation->employee_id;
    }

    /**
     * Restricts $query to the evaluations $user may view (the same rules as canView()).
     *
     * @param  Builder<EmployeeEvaluation>  $query
     * @return Builder<EmployeeEvaluation>
     */
    public function visibleTo(Builder $query, User $user): Builder
    {
        if (! $user->is_active) {
            return $query->whereRaw('false');
        }

        $employee = $user->employee;
        $viewAll = $user->can(Permission::EvaluationsViewAll->value);
        $manage = $user->can(Permission::PerformanceManage->value);
        $managed = $employee?->managedDepartmentSubtreeIds() ?? [];

        return $query->where(function (Builder $visible) use ($employee, $viewAll, $manage, $managed): void {
            $visible->when($employee !== null, fn (Builder $own) => $own->where(fn (Builder $mine) => $mine
                ->where('employee_id', $employee?->id)
                ->whereIn('status', [EvaluationStatus::Submitted->value, EvaluationStatus::Acknowledged->value])));

            if ($viewAll) {
                $visible->orWhere(fn (Builder $all) => $all->when($employee !== null, fn (Builder $q) => $q->where('employee_id', '!=', $employee?->id)));

                return;
            }

            if ($manage) {
                $visible->orWhere(fn (Builder $admin) => $admin->where('evaluated_by_administration', true)
                    ->when($employee !== null, fn (Builder $q) => $q->where('employee_id', '!=', $employee?->id)));
            }

            if ($employee !== null) {
                $visible->orWhere('evaluator_employee_id', $employee->id)
                    ->orWhere(fn (Builder $managed_) => $managed_
                        ->where('employee_id', '!=', $employee->id)
                        ->whereHas('employee', fn (Builder $staff) => $staff->whereIn('department_id', $managed)));
            }
        });
    }
}
