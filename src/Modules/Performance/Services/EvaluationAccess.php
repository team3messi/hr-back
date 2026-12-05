<?php

declare(strict_types=1);

namespace Modules\Performance\Services;

use Illuminate\Database\Eloquent\Builder;
use Modules\Employees\Models\Employee;
use Modules\Identity\Enums\Permission;
use Modules\Identity\Enums\Role;
use Modules\Identity\Models\User;
use Modules\Performance\Enums\EvaluationStatus;
use Modules\Performance\Models\EmployeeEvaluation;

/**
 * Who sees and who acts on an evaluation (M2, M3). Visibility: ONLY the employee (once submitted), their manager(s)
 * (the evaluator and any current manager above them) and Admin/HR (evaluations.view_all). The CEO role gives nothing.
 *  - fill / submit a draft: the evaluator, and (V56) anyone with performance.manage (HR) on ANY draft; excluding a
 *    draft stays with the evaluator (performance.manage for an Administration form). Never one's own form;
 *  - reopen / reassign: performance.manage (never one's own form);
 *  - acknowledge / comment: the employee; HR response: evaluations.respond;
 *  - add a form outside the monthly opening (V41): performance.manage or one of the employee's managers.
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

        // G-12 / H-08: the stored evaluator gives access only while they are still one of the employee's managers
        // (covered by isManagerOf) or an HR member: never "lasting" access once they leave HR or the chain.
        return $employee !== null
            && (($employee->id === $evaluation->evaluator_employee_id && $user->hasRole(Role::Hr->value))
                || $employee->isManagerOf($evaluation->employee));
    }

    public function canEvaluate(User $user, EmployeeEvaluation $evaluation): bool
    {
        // V56 (owner): HR may fill and submit any draft (never their own); the submission records who did it.
        if ($user->is_active && ! $this->isOwn($user, $evaluation) && $user->can(Permission::PerformanceManage->value)) {
            return true;
        }

        return $this->isEvaluator($user, $evaluation);
    }

    /** The form's own evaluator (performance.manage for an Administration form): who may also exclude it. */
    public function isEvaluator(User $user, EmployeeEvaluation $evaluation): bool
    {
        if (! $user->is_active || $this->isOwn($user, $evaluation)) {
            return false;
        }

        if ($evaluation->evaluated_by_administration) {
            return $user->can(Permission::PerformanceManage->value);
        }

        // G-12: the stored evaluator must STILL be one of the employee's managers or an HR member.
        return $user->employee_id !== null && $user->employee_id === $evaluation->evaluator_employee_id
            && ($user->hasRole(Role::Hr->value) || ($user->employee?->isManagerOf($evaluation->employee) ?? false));
    }

    /**
     * V41: add an evaluation for an employee outside the monthly opening: HR (performance.manage) or one of the
     * employee's managers; never for oneself.
     */
    public function canAdd(User $user, Employee $employee): bool
    {
        if (! $user->is_active || $user->employee_id === $employee->id) {
            return false;
        }

        return $user->can(Permission::PerformanceManage->value)
            || ($user->employee?->isManagerOf($employee) ?? false);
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
        $isHr = $user->hasRole(Role::Hr->value);

        return $query->where(function (Builder $visible) use ($employee, $viewAll, $manage, $managed, $isHr): void {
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
                // G-12: as the stored evaluator only while an HR member (managers are covered by the subtree below).
                $visible->when($isHr, fn (Builder $q) => $q->orWhere('evaluator_employee_id', $employee->id))
                    ->orWhere(fn (Builder $managed_) => $managed_
                        ->where('employee_id', '!=', $employee->id)
                        ->whereHas('employee', fn (Builder $staff) => $staff->whereIn('department_id', $managed)));
            }
        });
    }
}
