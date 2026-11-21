<?php

declare(strict_types=1);

namespace Modules\Identity\Services;

use Modules\Complaints\Contracts\ComplaintVisibility;
use Modules\Identity\Enums\Role;
use Modules\Identity\Models\PasswordResetRequest;
use Modules\Identity\Models\User;

/** H-01: who sees and who decides a password-reset request for an account without an email. */
final class PasswordResetApproval
{
    /**
     * An active CEO or Deputy CEO; never the requester (two people), the account itself, nor anyone accused in an open
     * complaint of that employee; V7 for sensitive accounts.
     */
    public static function mayDecide(User $decider, PasswordResetRequest $request): bool
    {
        $account = $request->user;

        if (! $decider->is_active || ! $decider->hasRole([Role::Ceo->value, Role::DeputyCeo->value])
            || $decider->id === $request->requested_by_user_id || $decider->id === $account->id) {
            return false;
        }

        // Owner (H-01): someone accused in an open complaint of this employee never approves their reset.
        $employee = $account->employee;
        if ($employee !== null && app(ComplaintVisibility::class)->isPartyToOpenComplaintOf($decider, $employee)) {
            return false;
        }

        return AccountAuthority::sensitiveRequirement($account) === null || AccountAuthority::may($decider, $account);
    }

    /**
     * Owner decision 2: when EVERY active seat holder is accused in an open complaint of this employee, nobody may
     * approve, so the request is refused at once ("contact management directly"). Vacant seats just leave it waiting.
     */
    public static function allSeatHoldersAreParties(User $account): bool
    {
        $employee = $account->employee;

        if ($employee === null) {
            return false;
        }

        $holders = User::role([Role::Ceo->value, Role::DeputyCeo->value])->where('is_active', true)->get();
        $visibility = app(ComplaintVisibility::class);

        return $holders->isNotEmpty() && $holders->every(fn (User $holder): bool => $visibility->isPartyToOpenComplaintOf($holder, $employee));
    }

    /** The CEO / Deputy CEO and the requester; never a request about yourself. */
    public static function maySee(User $viewer, PasswordResetRequest $request): bool
    {
        if (! $viewer->is_active || $viewer->id === $request->user_id) {
            return false;
        }

        return $viewer->id === $request->requested_by_user_id || $viewer->hasRole([Role::Ceo->value, Role::DeputyCeo->value]);
    }
}
