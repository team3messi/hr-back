<?php

declare(strict_types=1);

namespace Modules\Correspondence\Services;

use Illuminate\Database\Eloquent\Builder;
use Modules\Correspondence\Models\Correspondence;
use Modules\Correspondence\Models\CorrespondenceAssignee;
use Modules\Correspondence\Models\CorrespondenceConcern;
use Modules\Identity\Enums\Permission;
use Modules\Identity\Enums\Role;
use Modules\Identity\Models\User;
use Modules\Shared\Services\OwnRecordGuard;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Who sees and works on a letter (PHASE_11_PLAN §0.5 CO1, CO2, CO4, C4):
 *  - see: HR (`correspondence.manage`), the CEO, the Deputy CEO and the ACTIVE assignees; a CONFIDENTIAL letter never
 *    by a person it concerns, whatever their role. Everyone else: 404, the same as an unknown id (lists, search too);
 *  - register / edit / assign / reopen: `correspondence.manage` (on letters they see);
 *  - status (in_progress / closed), comments, attachments: HR and the active assignees (CO4); the CEO / Deputy read only.
 */
final class CorrespondenceAccess
{
    public function mayView(User $user, Correspondence $letter): bool
    {
        if ($this->excluded($user, $letter)) {
            return false;
        }

        return $this->readsAll($user) || $this->isAssignee($user, $letter);
    }

    /** 404 unless $user may see $letter (M-1). */
    public function ensureVisible(User $user, Correspondence $letter): void
    {
        if (! $this->mayView($user, $letter)) {
            throw new NotFoundHttpException;
        }
    }

    public function mayManage(User $user, Correspondence $letter): bool
    {
        return $user->can(Permission::CorrespondenceManage->value) && $this->mayView($user, $letter);
    }

    /** CO4: status, comments and attachments: HR and the active assignees. */
    public function mayWork(User $user, Correspondence $letter): bool
    {
        return $this->mayView($user, $letter) && ($user->can(Permission::CorrespondenceManage->value) || $this->isAssignee($user, $letter));
    }

    public function isAssignee(User $user, Correspondence $letter): bool
    {
        return CorrespondenceAssignee::query()->where('correspondence_id', $letter->id)->where('user_id', $user->id)->whereNull('removed_at')->exists();
    }

    /** C4: may $employeeId be assigned / remain assigned to $letter? (never a person a confidential letter concerns). */
    public function concerns(Correspondence $letter, ?string $employeeId): bool
    {
        return $employeeId !== null && $letter->is_confidential
            && CorrespondenceConcern::query()->where('correspondence_id', $letter->id)->where('employee_id', OwnRecordGuard::canonical($employeeId))->exists();
    }

    /**
     * The letters $user may see, scoped FIRST (filters only narrow afterwards).
     *
     * @param  Builder<Correspondence>  $query
     * @return Builder<Correspondence>
     */
    public function scope(Builder $query, User $user): Builder
    {
        $own = $user->employee_id;

        if ($own !== null) {
            $query->where(fn (Builder $q) => $q->where('is_confidential', false)
                ->orWhereNotExists(fn ($c) => $c->selectRaw('1')->from('correspondence_concerns')
                    ->whereColumn('correspondence_concerns.correspondence_id', 'correspondence.id')
                    ->where('correspondence_concerns.employee_id', $own)));
        }

        if ($this->readsAll($user)) {
            return $query;
        }

        return $query->whereExists(fn ($a) => $a->selectRaw('1')->from('correspondence_assignees')
            ->whereColumn('correspondence_assignees.correspondence_id', 'correspondence.id')
            ->where('correspondence_assignees.user_id', $user->id)
            ->whereNull('correspondence_assignees.removed_at'));
    }

    /** HR, the CEO and the Deputy CEO read every letter (C4 aside). */
    public function readsAll(User $user): bool
    {
        return $user->can(Permission::CorrespondenceManage->value) || $user->hasRole([Role::Ceo->value, Role::DeputyCeo->value]);
    }

    private function excluded(User $user, Correspondence $letter): bool
    {
        return $this->concerns($letter, $user->employee_id);
    }
}
