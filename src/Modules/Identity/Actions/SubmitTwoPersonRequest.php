<?php

declare(strict_types=1);

namespace Modules\Identity\Actions;

use Illuminate\Validation\ValidationException;
use Modules\Identity\Enums\PasswordResetRequestKind;
use Modules\Identity\Enums\PasswordResetRequestStatus;
use Modules\Identity\Events\PasswordResetRequested;
use Modules\Identity\Models\PasswordResetRequest;
use Modules\Identity\Models\User;
use Modules\Identity\Services\RoleGrantGuard;

/**
 * H-01 / G-44: opens a request the CEO or the Deputy CEO must approve: a password reset for an account without an
 * email, or a FIRST email for an account that has already logged in. One pending request per account. Refused at once
 * when every active seat holder is a party to an open complaint of that employee (owner decision 2).
 * Run inside the caller's transaction, with the account row locked.
 */
final class SubmitTwoPersonRequest
{
    /** @throws ValidationException */
    public function handle(User $account, User $requester, PasswordResetRequestKind $kind, ?string $email = null): PasswordResetRequest
    {
        // H-29: never for a sensitive account (its email is set on the server only).
        if (RoleGrantGuard::protectedChanges([], array_values(array_filter($account->getRoleNames()->all(), is_string(...))))['added'] !== []) {
            throw ValidationException::withMessages(['user' => __('identity.sensitive_needs_email')]);
        }

        // M-1 (owner, 2026-11-22, superseding decision 2): even when every seat holder is a party (or the other seat
        // is vacant) the request is accepted and waits; a refusal would tell HR that a complaint exists.

        $pending = PasswordResetRequest::query()->where('user_id', $account->id)->where('status', PasswordResetRequestStatus::Pending)->first();

        if ($pending instanceof PasswordResetRequest) {
            // M-1: only the requester (who sees their request) is told why; anyone else gets a generic refusal that
            // names no record they may not see.
            throw ValidationException::withMessages(['user' => __($pending->requested_by_user_id === $requester->id
                ? 'identity.reset_request_pending'
                : 'identity.action_not_possible_now')]);
        }

        $request = PasswordResetRequest::query()->create([
            'user_id' => $account->id,
            'requested_by_user_id' => $requester->id,
            'kind' => $kind,
            'email' => $email,
            'status' => PasswordResetRequestStatus::Pending,
        ]);

        PasswordResetRequested::dispatch($request->id);

        return $request;
    }
}
