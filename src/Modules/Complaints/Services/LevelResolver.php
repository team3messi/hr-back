<?php

declare(strict_types=1);

namespace Modules\Complaints\Services;

use Illuminate\Validation\ValidationException;
use Modules\Complaints\Enums\ComplaintLevel;
use Modules\Complaints\Enums\ComplaintPartyType;
use Modules\Complaints\Enums\ForcedLevelReason;
use Modules\Employees\Models\Employee;
use Modules\Identity\Enums\Role;
use Modules\Identity\Models\User;
use Modules\Organization\Models\Department;

/**
 * The minimum level each accused party forces; the strictest one wins.
 *  - V30: the CEO (or a department the CEO runs) can't be named in a new complaint (PreviewComplaintLevel refuses it,
 *    namesTheCeo()); the Ceo reason below only re-evaluates complaints filed before V30 (they stay with the Deputy);
 *  - the complainant is the CEO and Admin/HR is accused → ceo_accused (the Deputy CEO alone: the CEO can't handle
 *    their own complaint);
 *  - Admin/HR staff (the hr role, the Admin & HR director, a member of a department flagged is_admin_hr or below it)
 *    or an Admin/HR department → very confidential;
 *  - the deputy CEO → very confidential;
 *  - a manager with rights over the complainant, or the complainant's own department or an ancestor → confidential;
 *  - anyone or anything else (colleague, unrelated manager / department) → normal.
 * The complainant can't accuse themselves.
 */
final readonly class LevelResolver
{
    public function __construct(private ComplaintSettings $settings) {}

    /**
     * @return array{level: ComplaintLevel, reason: ForcedLevelReason}
     *
     * @throws ValidationException when the party can't be accused
     */
    public function forParty(Employee $complainant, ComplaintPartyType $type, Employee|Department $party): array
    {
        $complainantIsCeo = $this->hasRole($complainant->user, Role::Ceo);

        if ($party instanceof Department) {
            return $this->forDepartment($complainant, $party, $complainantIsCeo);
        }

        if ($party->id === $complainant->id) {
            throw ValidationException::withMessages(['accused' => __('complaints.cannot_accuse_self')]);
        }

        $user = $party->user;

        if ($this->hasRole($user, Role::Ceo)) {
            return $this->result(ComplaintLevel::CeoAccused, ForcedLevelReason::Ceo);
        }

        // The Deputy CEO seat is tagged as such before any other rule (H-25 / G-17): the frozen reason then says the
        // complaint is against the Deputy, even if that person later loses the role.
        if ($this->hasRole($user, Role::DeputyCeo)) {
            return $this->result(ComplaintLevel::VeryConfidential, ForcedLevelReason::DeputyCeo);
        }

        if ($this->isAdminHrStaff($party)) {
            return $this->result($complainantIsCeo ? ComplaintLevel::CeoAccused : ComplaintLevel::VeryConfidential, ForcedLevelReason::AdministrationHrStaff);
        }

        if ($party->isManagerOf($complainant)) {
            return $this->result(ComplaintLevel::Confidential, ForcedLevelReason::ComplainantsManager);
        }

        return $this->result(ComplaintLevel::Normal, ForcedLevelReason::None);
    }

    /**
     * A department as an entity (project owner decision): the strictest of its own rule (the Admin/HR department → very
     * confidential, or ceo_accused for the CEO's complaint; the complainant's own department or an ancestor →
     * confidential; otherwise normal) and the level its CURRENT manager would force if named (a department run by the
     * CEO, i.e. the CEO's office → ceo_accused; by Admin/HR staff or the deputy → very confidential; by a manager above
     * the complainant → confidential). Its manager and members are parties either way.
     *
     * @return array{level: ComplaintLevel, reason: ForcedLevelReason}
     */
    private function forDepartment(Employee $complainant, Department $department, bool $complainantIsCeo): array
    {
        // G-38: also a department ABOVE Administration & HR (its subtree contains a flagged one): it is accused too.
        // Owner decisions: except the whole company, i.e. the root when it is the ONLY top-level department, which stays
        // normal and waits in HR (owner #1). With several roots a root is just a department.
        $wholeCompany = $department->parent_id === null && Department::query()->whereNull('parent_id')->count() === 1;
        $containsAdminHr = ! $wholeCompany
            && array_intersect($department->subtreeIds(), $this->adminHrDepartmentIds()) !== [];

        if ($this->isAdminHrDepartment($department) || $containsAdminHr) {
            $own = $this->result($complainantIsCeo ? ComplaintLevel::CeoAccused : ComplaintLevel::VeryConfidential, ForcedLevelReason::AdministrationHrDepartment);
        } elseif (in_array($complainant->department_id, $department->subtreeIds(), true)) {
            $own = $this->result(ComplaintLevel::Confidential, ForcedLevelReason::ComplainantsDepartment);
        } else {
            $own = $this->result(ComplaintLevel::Normal, ForcedLevelReason::None);
        }

        $manager = $department->manager;

        // No manager, or the complainant runs it: the department rule.
        if ($manager === null || $manager->id === $complainant->id) {
            return $own;
        }

        $byManager = $this->forParty($complainant, ComplaintPartyType::Employee, $manager);

        // An executive manager's reason wins a tie (H-25: the complaint is against the Deputy / CEO as a person).
        $executive = in_array($byManager['reason'], [ForcedLevelReason::Ceo, ForcedLevelReason::DeputyCeo], true);

        return $byManager['level']->isAbove($own['level']) || ($executive && ! $own['level']->isAbove($byManager['level'])) ? $byManager : $own;
    }

    /**
     * V30: whether $party is the current CEO, or a department the current CEO manages (the CEO's own office named by
     * the CEO themselves is not "naming the CEO").
     */
    public function namesTheCeo(Employee $complainant, Employee|Department $party): bool
    {
        $person = $party instanceof Department ? $party->manager : $party;

        return $person !== null && $person->id !== $complainant->id && $this->hasRole($person->user, Role::Ceo);
    }

    /** The hr role (Administration & HR), the designated director, or a member of an Admin/HR-flagged department (subtree). */
    public function isAdminHrStaff(Employee $employee): bool
    {
        $user = $employee->user;

        if ($this->hasRole($user, Role::Hr)) {
            return true;
        }

        if ($user !== null && $user->id === $this->settings->director()?->id) {
            return true;
        }

        return in_array($employee->department_id, $this->adminHrDepartmentIds(), true);
    }

    public function isAdminHrDepartment(Department $department): bool
    {
        return in_array($department->id, $this->adminHrDepartmentIds(), true);
    }

    /** @return list<string> flagged departments and everything below them */
    private function adminHrDepartmentIds(): array
    {
        /** @var list<string> $flagged */
        $flagged = Department::query()->where('is_admin_hr', true)->pluck('id')->all();

        return Department::subtreeIdsOf($flagged);
    }

    private function hasRole(?User $user, Role $role): bool
    {
        return $user !== null && $user->hasRole($role->value);
    }

    /** @return array{level: ComplaintLevel, reason: ForcedLevelReason} */
    private function result(ComplaintLevel $level, ForcedLevelReason $reason): array
    {
        return ['level' => $level, 'reason' => $reason];
    }
}
