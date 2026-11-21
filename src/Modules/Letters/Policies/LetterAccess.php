<?php

declare(strict_types=1);

namespace Modules\Letters\Policies;

use Modules\Employees\Models\Employee;
use Modules\Identity\Enums\Permission;
use Modules\Identity\Enums\Role;
use Modules\Identity\Models\User;
use Modules\Letters\Enums\ThankYouStatus;
use Modules\Letters\Enums\WarningStatus;
use Modules\Letters\Models\ThankYouLetter;
use Modules\Letters\Models\Warning;

/**
 * Who sees what in Letters (G3 #7, G4 #11):
 *  - thank-you letters: full view for the drafters / approver (thank_you.draft / approve), HR (letter templates),
 *    the Deputy CEO for letters to the CEO (V10: they approve those), and the recipient once issued (never their own draft);
 *    the recipient's manager (subtree) only sees that one was issued (title + date);
 *  - warnings: full view for HR (warnings.manage) and the Deputy CEO (warnings.decide, V3), EXCEPT on a case about
 *    themselves; the employee (whoever they are) from "recorded" on, without HR's internal proposal, evidence or the
 *    decision before being informed; the recommending manager: status + final level only.
 */
final class LetterAccess
{
    public function thankYouStaff(User $user): bool
    {
        return $user->can(Permission::ThankYouDraft->value)
            || $user->can(Permission::ThankYouApprove->value)
            || $user->can(Permission::LetterTemplatesManage->value);
    }

    public function thankYouFull(User $user, ThankYouLetter $letter): bool
    {
        if ($this->isRecipient($user, $letter)) {
            return $letter->status === ThankYouStatus::Issued;
        }

        return $this->thankYouStaff($user) || ($this->recipientIsCeo($letter) && $user->is_active && $user->hasRole(Role::DeputyCeo->value));
    }

    /**
     * V10: a letter TO the CEO is approved by the DEPUTY CEO (the CEO never approves their own); every other letter by
     * thank_you.approve (the CEO). Nobody approves a letter addressed to themselves.
     */
    public function canApproveThankYou(User $user, ThankYouLetter $letter): bool
    {
        if ($this->isRecipient($user, $letter)) {
            return false;
        }

        return $this->recipientIsCeo($letter)
            ? $user->is_active && $user->hasRole(Role::DeputyCeo->value)
            : $user->can(Permission::ThankYouApprove->value);
    }

    /** Owner decision: nobody drafts (or edits, cancels) a thank-you letter for themselves. */
    public function canDraftThankYouFor(User $user, string $employeeId): bool
    {
        // Canonical ids: an upper-case UUID must not slip past the self-check (audit §6.5).
        return $user->can(Permission::ThankYouDraft->value)
            && ($user->employee_id === null || strtolower($user->employee_id) !== strtolower($employeeId));
    }

    public function isRecipient(User $user, ThankYouLetter $letter): bool
    {
        return $user->employee_id !== null && $user->employee_id === $letter->employee_id;
    }

    public function recipientIsCeo(ThankYouLetter $letter): bool
    {
        return $letter->employee->user?->hasRole(Role::Ceo->value) ?? false;
    }

    /** The employee's manager: title + date of an issued letter only. */
    public function thankYouSummary(User $user, ThankYouLetter $letter): bool
    {
        return $letter->status === ThankYouStatus::Issued && $this->managesEmployee($user, $letter->employee_id);
    }

    /** HR or the Deputy CEO (the full view), or the CEO on a case about the Deputy CEO; never on one's own case. */
    public function warningFull(User $user, ?Warning $warning = null): bool
    {
        if ($warning !== null && $this->isSubject($user, $warning)) {
            return false;
        }

        return $this->isWarningStaff($user) || ($warning !== null && $this->ceoDecidesFor($user, $warning));
    }

    /**
     * Owner decision (Phase 9): who gives the FINAL decision. The warnings.decide holder (the Deputy CEO), or the CEO
     * when the case is about the Deputy CEO; never the subject; never an HR user (HR only proposes).
     */
    public function canDecideWarning(User $user, Warning $warning): bool
    {
        if (! $user->is_active || $this->isSubject($user, $warning) || $user->hasRole(Role::Hr->value)
            || $this->isRecommender($user, $warning)) {
            return false; // G-42: whoever recommended a warning never decides it (no accuser judges)
        }

        // V20 cross-checks: a case about one executive is decided ONLY by the other seat's holder, never by a
        // warnings.decide holder or delegate; a vacant seat leaves the case pending.
        if ($this->subjectIsDeputyCeo($warning)) {
            return $user->hasRole(Role::Ceo->value);
        }

        if ($this->subjectIsCeo($warning)) {
            return $user->hasRole(Role::DeputyCeo->value);
        }

        // G-42: a case the Deputy CEO recommended goes to the CEO (the cross-check), or waits for the seat.
        if ($this->recommenderIsDeputyCeo($warning)) {
            return $user->hasRole(Role::Ceo->value);
        }

        return $user->can(Permission::WarningsDecide->value);
    }

    public function subjectIsDeputyCeo(Warning $warning): bool
    {
        return $warning->employee->user?->hasRole(Role::DeputyCeo->value) ?? false;
    }

    /** G-42: the manager who recommended the case (manager-started warnings). */
    public function isRecommender(User $user, Warning $warning): bool
    {
        return $user->employee_id !== null && $user->employee_id === $warning->recommended_by_employee_id;
    }

    /** G-42: the case was recommended by the Deputy CEO, so the CEO decides it (and is told of the proposal). */
    public function recommenderIsDeputyCeo(Warning $warning): bool
    {
        return $warning->recommended_by_employee_id !== null
            && ($warning->recommendedBy?->user?->hasRole(Role::DeputyCeo->value) ?? false);
    }

    /** The cases the CEO decides instead of the Deputy CEO: about the Deputy, or recommended by them (V18, G-42). */
    public function ceoIsDecider(Warning $warning): bool
    {
        return ! $this->subjectIsCeo($warning) && ($this->subjectIsDeputyCeo($warning) || $this->recommenderIsDeputyCeo($warning));
    }

    public function subjectIsCeo(Warning $warning): bool
    {
        return $warning->employee->user?->hasRole(Role::Ceo->value) ?? false;
    }

    private function ceoDecidesFor(User $user, Warning $warning): bool
    {
        return $user->is_active && $user->hasRole(Role::Ceo->value) && $this->ceoIsDecider($warning);
    }

    public function isWarningStaff(User $user): bool
    {
        return $user->can(Permission::WarningsManage->value) || $user->can(Permission::WarningsDecide->value);
    }

    /** The person the case is about: always the employee view, even when they are HR or Administration staff. */
    public function isSubject(User $user, Warning $warning): bool
    {
        return $user->employee_id !== null && $user->employee_id === $warning->employee_id;
    }

    public function warningAsEmployee(User $user, Warning $warning): bool
    {
        return $this->isSubject($user, $warning) && ! in_array($warning->status, [WarningStatus::Recommended, WarningStatus::Dismissed], true);
    }

    public function warningAsRecommender(User $user, Warning $warning): bool
    {
        return $warning->recommended_by_employee_id !== null && $user->employee_id === $warning->recommended_by_employee_id;
    }

    public function managesEmployee(User $user, string $employeeId): bool
    {
        $manager = $user->employee;
        $employee = Employee::query()->find($employeeId);

        return $manager instanceof Employee && $employee instanceof Employee && $manager->isManagerOf($employee);
    }
}
