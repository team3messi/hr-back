<?php

declare(strict_types=1);

namespace Modules\Training\Services;

use Illuminate\Database\Eloquent\Builder;
use Modules\Identity\Enums\Permission;
use Modules\Identity\Enums\Role;
use Modules\Identity\Models\User;
use Modules\Organization\Models\Department;
use Modules\Shared\Services\OwnRecordGuard;
use Modules\Training\Models\Training;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * T5: who sees a training: the employee its own; a department head the employees of the department it manages (the
 * EXACT department, view only); HR (training.manage) all; the CEO / Deputy all, read-only. Anyone else: 404 (M-1).
 * T4: who decides: OwnRecordGuard (HR, never its own; an HR member's own by another HR member, the CEO / Deputy only
 * when none).
 */
final class TrainingAccess
{
    /**
     * @param  Builder<Training>  $query
     * @return Builder<Training>
     */
    public function scope(Builder $query, User $user): Builder
    {
        if ($this->seesAll($user)) {
            return $query;
        }

        $own = $user->employee_id;

        if ($own === null) {
            return $query->whereRaw('1 = 0');
        }

        return $query->where(function (Builder $q) use ($own): void {
            $q->where('employee_id', $own)
                ->orWhereHas('employee', fn (Builder $e) => $e->whereIn('department_id', Department::query()->select('id')->where('manager_employee_id', $own)));
        });
    }

    public function mayView(User $user, Training $training): bool
    {
        return $user->is_active && $this->scope(Training::query()->whereKey($training->id), $user)->exists();
    }

    /** The training the user may see, else 404 (the same as an unknown id). */
    public function visible(User $user, string $id): Training
    {
        $training = $this->scope(Training::query()->with('employee'), $user)->whereKey($id)->first();

        return $training instanceof Training ? $training : throw new NotFoundHttpException;
    }

    /** T4 / H-04: may this user approve or reject this training (whatever its state)? */
    public function mayDecide(User $user, Training $training): bool
    {
        return OwnRecordGuard::mayActOn($user, $training->employee_id, Permission::TrainingManage);
    }

    /** T3: only the employee the training is about withdraws it. */
    public function isOwner(User $user, Training $training): bool
    {
        return OwnRecordGuard::isOwn($user, $training->employee_id);
    }

    /** Inside a transaction: the training locked FOR UPDATE and still under review (409 once decided or withdrawn). */
    public static function lockUnderReview(Training $training): Training
    {
        $locked = Training::query()->whereKey($training->id)->lockForUpdate()->firstOrFail();

        if (! $locked->isUnderReview()) {
            throw new ConflictHttpException(__('training.not_under_review'));
        }

        return $locked;
    }

    private function seesAll(User $user): bool
    {
        return $user->can(Permission::TrainingManage->value) || $user->hasRole([Role::Ceo->value, Role::DeputyCeo->value]);
    }
}
