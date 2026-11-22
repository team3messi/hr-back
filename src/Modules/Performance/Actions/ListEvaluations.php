<?php

declare(strict_types=1);

namespace Modules\Performance\Actions;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Modules\Identity\Enums\Permission;
use Modules\Identity\Models\User;
use Modules\Performance\Enums\EvaluationStatus;
use Modules\Performance\Models\EmployeeEvaluation;
use Modules\Performance\Services\EvaluationAccess;

/**
 * Evaluations the user may see (EvaluationAccess), newest month first:
 *  - mine: my own (submitted / acknowledged);
 *  - to_evaluate: forms I fill (my evaluator forms; Administration-evaluated forms for performance.manage);
 *  - all (default): everything visible.
 */
final readonly class ListEvaluations
{
    public function __construct(private EvaluationAccess $access) {}

    /**
     * @param  array{cycle_id: string|null, department_id: string|null, employee_id: string|null, status: EvaluationStatus|null, year: int|null, month: int|null}  $filters
     * @return LengthAwarePaginator<int, EmployeeEvaluation>
     */
    public function handle(User $user, string $scope, array $filters, int $perPage): LengthAwarePaginator
    {
        $query = $this->access->visibleTo(EmployeeEvaluation::query(), $user)->with(['cycle', 'employee', 'department', 'evaluator', 'scores']);

        $employeeId = $user->employee_id;

        $query = match ($scope) {
            'mine' => $employeeId === null ? $query->whereRaw('false') : $query->where('employee_id', $employeeId),
            'to_evaluate' => $query->where(fn (Builder $forms) => $forms
                ->when($employeeId !== null, fn (Builder $mine) => $mine->where('evaluator_employee_id', $employeeId), fn (Builder $none) => $none->whereRaw('false'))
                ->when($user->can(Permission::PerformanceManage->value), fn (Builder $admin) => $admin->orWhere('evaluated_by_administration', true)))
                ->when($employeeId !== null, fn (Builder $notOwn) => $notOwn->where('employee_id', '!=', $employeeId)),
            default => $query,
        };

        return $query
            ->when($filters['cycle_id'] !== null, fn (Builder $q) => $q->where('cycle_id', $filters['cycle_id']))
            ->when($filters['department_id'] !== null, fn (Builder $q) => $q->where('department_id', $filters['department_id']))
            ->when($filters['employee_id'] !== null, fn (Builder $q) => $q->where('employee_id', $filters['employee_id']))
            ->when($filters['status'] !== null, fn (Builder $q) => $q->where('status', $filters['status']?->value))
            ->when($filters['year'] !== null || $filters['month'] !== null, fn (Builder $q) => $q->whereHas('cycle', fn (Builder $c) => $c
                ->when($filters['year'] !== null, fn (Builder $y) => $y->where('year', $filters['year']))
                ->when($filters['month'] !== null, fn (Builder $m) => $m->where('month', $filters['month']))))
            ->join('performance_cycles', 'performance_cycles.id', '=', 'employee_evaluations.cycle_id')
            ->orderByDesc('performance_cycles.year')
            ->orderByDesc('performance_cycles.month')
            ->orderBy('employee_evaluations.id')
            ->select('employee_evaluations.*')
            ->paginate($perPage);
    }
}
