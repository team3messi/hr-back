<?php

declare(strict_types=1);

namespace Modules\Recruitment\Services;

use Illuminate\Database\Eloquent\Builder;
use Modules\Identity\Enums\Permission;
use Modules\Identity\Models\User;
use Modules\Organization\Models\Department;
use Modules\Recruitment\Models\Candidate;
use Modules\Shared\Services\OwnRecordGuard;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Who sees and does what with candidates (§0.5 R1–R4, §6 matrix):
 *  - HR (`recruitment.manage`): everything (create, edit, stages, all notes, CV, convert);
 *  - the head of the EXACT hiring department (R1; not a parent department's head): views its department's candidates
 *    (without phone, email or the rejection note), reads / adds interview notes, downloads the CV;
 *  - anyone else: the candidate does not exist (404), the list is refused (403).
 */
final class CandidateAccess
{
    public function manages(User $user): bool
    {
        return $user->is_active && $user->can(Permission::RecruitmentManage->value);
    }

    /** R1: the user is the active head of the candidate's exact hiring department. */
    public function heads(User $user, Candidate $candidate): bool
    {
        return in_array($candidate->department_id, $this->headedDepartments($user), true);
    }

    public function mayView(User $user, Candidate $candidate): bool
    {
        return $this->manages($user) || $this->heads($user, $candidate);
    }

    /** A candidate the user may not see answers 404 (M-1), like an unknown one. */
    public function ensureVisible(User $user, Candidate $candidate): void
    {
        if (! $this->mayView($user, $candidate)) {
            throw new NotFoundHttpException;
        }
    }

    public function mayList(User $user): bool
    {
        return $this->manages($user) || $this->headedDepartments($user) !== [];
    }

    /**
     * The list scope, applied before any filter: all for HR, else the departments the user heads exactly.
     *
     * @param  Builder<Candidate>  $query
     * @return Builder<Candidate>
     */
    public function scope(Builder $query, User $user): Builder
    {
        return $this->manages($user) ? $query : $query->whereIn('department_id', $this->headedDepartments($user));
    }

    /** @return list<string> the departments this user is the active head of (exact, no subtree) */
    public function headedDepartments(User $user): array
    {
        if (! $user->is_active || $user->employee_id === null || $user->employee?->isActive() !== true) {
            return [];
        }

        return array_values(array_map('strval', Department::query()->where('manager_employee_id', $user->employee_id)->pluck('id')->all()));
    }

    /** The active head's user of a department, for the notices (R9); null when none. */
    public function headUser(string $departmentId): ?User
    {
        $head = Department::query()->whereKey($departmentId)->value('manager_employee_id');

        if (! is_string($head)) {
            return null;
        }

        $user = User::query()->where('employee_id', $head)->where('is_active', true)->first();

        return $user instanceof User && $user->employee?->isActive() === true && OwnRecordGuard::same($user->employee_id, $head) ? $user : null;
    }
}
