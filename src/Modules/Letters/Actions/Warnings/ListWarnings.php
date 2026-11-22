<?php

declare(strict_types=1);

namespace Modules\Letters\Actions\Warnings;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Modules\Identity\Enums\Role;
use Modules\Identity\Models\User;
use Modules\Letters\Enums\WarningStatus;
use Modules\Letters\Models\Warning;
use Modules\Letters\Policies\LetterAccess;

/**
 * Warning cases, newest first. HR and the Deputy CEO: all (filterable), except their own case while it is only a
 * recommendation. Others: their own cases from "recorded" on, plus the cases they recommended (#11); the CEO also the
 * cases they decide (G-32); no status filter.
 */
final readonly class ListWarnings
{
    public function __construct(private LetterAccess $access) {}

    /** @return LengthAwarePaginator<int, Warning> */
    public function handle(User $user, ?string $employeeId, ?WarningStatus $status, int $perPage): LengthAwarePaginator
    {
        $query = Warning::query()->with(['employee', 'attachments']);

        if ($this->access->isWarningStaff($user)) {
            // Staff see every case, except their own while it is only a recommendation (then as the employee).
            $own = $user->employee_id;

            if ($own !== null) {
                $query->where(fn (Builder $visible) => $visible
                    ->where('employee_id', '!=', $own)
                    ->orWhereNotIn('status', [WarningStatus::Recommended, WarningStatus::Dismissed]));
            }
        } else {
            // The status filter would reveal the decision before the employee is informed: staff only.
            $status = null;
            $query->where(fn (Builder $visible) => $visible
                ->where(fn (Builder $own) => $own->where('employee_id', $user->employee_id)->whereNotIn('status', [WarningStatus::Recommended, WarningStatus::Dismissed]))
                ->orWhere(fn (Builder $mine) => $mine->whereNotNull('recommended_by_employee_id')->where('recommended_by_employee_id', $user->employee_id))
                // G-32: the CEO lists the cases they decide (about the Deputy CEO, or recommended by them; never about
                // a CEO), the same cases LetterAccess::warningFull lets them open.
                ->when($user->is_active && $user->hasRole(Role::Ceo->value), fn (Builder $q) => $q->orWhere(fn (Builder $ceo) => $ceo
                    ->whereNotIn('employee_id', $this->holders(Role::Ceo))
                    ->where(fn (Builder $deputy) => $deputy
                        ->whereIn('employee_id', $this->holders(Role::DeputyCeo))
                        ->orWhereIn('recommended_by_employee_id', $this->holders(Role::DeputyCeo))))));
        }

        return $query
            ->when($employeeId !== null, fn (Builder $q) => $q->where('employee_id', $employeeId))
            ->when($status !== null, fn (Builder $q) => $q->where('status', $status))
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate($perPage);
    }

    /** @return QueryBuilder employee ids of the holders of $role */
    private function holders(Role $role): QueryBuilder
    {
        return User::role($role->value)->whereNotNull('employee_id')->select('employee_id')->toBase();
    }
}
