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
 * The minimum level each accused party forces (Phase 5 plan §1); the strictest one wins.
 *  - the CEO → owner channel; the complainant is the CEO and Admin/HR is accused → owner channel;
 *  - Admin/HR staff (hr / administration role, the Admin & HR director, a member of a department flagged
 *    is_admin_hr or below it) or an Admin/HR department → very confidential;
 *  - the deputy CEO → very confidential;
 *  - a manager with rights over the complainant, or the complainant's own department or an ancestor → confidential;
 *  - anyone or anything else (colleague, unrelated manager / department) → normal.
 * The owner can't be accused (v1), nor can the complainant themselves.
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

        if ($this->hasRole($user, Role::Owner)) {
            throw ValidationException::withMessages(['accused' => __('complaints.cannot_accuse_owner')]);
        }

        if ($this->hasRole($user, Role::Ceo)) {
            return $this->result(ComplaintLevel::Owner, ForcedLevelReason::Ceo);
        }

        if ($this->isAdminHrStaff($party)) {
            return $this->result($complainantIsCeo ? ComplaintLevel::Owner : ComplaintLevel::VeryConfidential, ForcedLevelReason::AdministrationHrStaff);
        }

        if ($this->hasRole($user, Role::DeputyCeo)) {
            return $this->result(ComplaintLevel::VeryConfidential, ForcedLevelReason::DeputyCeo);
        }

        if ($party->isManagerOf($complainant)) {
            return $this->result(ComplaintLevel::Confidential, ForcedLevelReason::ComplainantsManager);
        }

        return $this->result(ComplaintLevel::Normal, ForcedLevelReason::None);
    }

    /**
     * A department as an entity (owner decision): the strictest of its own rule (the Admin/HR department → very
     * confidential, or the owner channel for the CEO's complaint; the complainant's own department or an ancestor →
     * confidential; otherwise normal) and the level its CURRENT manager would force if named (a department run by the
     * CEO → owner channel; by Admin/HR staff or the deputy → very confidential; by a manager above the complainant →
     * confidential). Its manager and members are parties either way.
     *
     * @return array{level: ComplaintLevel, reason: ForcedLevelReason}
     */
    private function forDepartment(Employee $complainant, Department $department, bool $complainantIsCeo): array
    {
        if ($this->isAdminHrDepartment($department)) {
            $own = $this->result($complainantIsCeo ? ComplaintLevel::Owner : ComplaintLevel::VeryConfidential, ForcedLevelReason::AdministrationHrDepartment);
        } elseif (in_array($complainant->department_id, $department->subtreeIds(), true)) {
            $own = $this->result(ComplaintLevel::Confidential, ForcedLevelReason::ComplainantsDepartment);
        } else {
            $own = $this->result(ComplaintLevel::Normal, ForcedLevelReason::None);
        }

        $manager = $department->manager;

        // No manager, the complainant runs it, or the owner runs it (the owner can't be accused): the department rule.
        if ($manager === null || $manager->id === $complainant->id || $this->hasRole($manager->user, Role::Owner)) {
            return $own;
        }

        $byManager = $this->forParty($complainant, ComplaintPartyType::Employee, $manager);

        return $byManager['level']->isAbove($own['level']) ? $byManager : $own;
    }

    /** hr / administration role, the designated director, or a member of an Admin/HR-flagged department (subtree). */
    public function isAdminHrStaff(Employee $employee): bool
    {
        $user = $employee->user;

        if ($this->hasRole($user, Role::Hr) || $this->hasRole($user, Role::Administration)) {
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
