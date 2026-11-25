<?php

declare(strict_types=1);

namespace Modules\Identity\Actions;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use Illuminate\Validation\ValidationException;
use Modules\Identity\Enums\PasswordResetRequestKind;
use Modules\Identity\Events\SensitivePasswordIssued;
use Modules\Identity\Events\TemporaryPasswordIssued;
use Modules\Identity\Models\PasswordResetRequest;
use Modules\Identity\Models\User;
use Modules\Identity\Services\AccountAuthority;
use Modules\Identity\Services\AuthTokens;
use Modules\Identity\Services\EmailChange;
use Modules\Identity\Services\RoleGrantGuard;
use Modules\Identity\Services\TemporaryPasswordGenerator;
use Modules\Shared\Enums\AuditAction;
use Modules\Shared\Models\AuditLog;
use Modules\Shared\Services\AuditLogger;
use Modules\Shared\Services\MailSwitch;

/**
 * Replaces a user's password with a generated temporary one (shown once), forces a change at
 * next login and logs out every device. A disabled account stays disabled (Q6).
 *
 * H-01 (G-03): only a brand-new ORDINARY account that has never logged in gets a readable temporary password (shown
 * once, change forced, the user told). Every other account (any account that has logged in, and every sensitive
 * one) gets a reset link at its OWN address instead; its password is unchanged until its holder uses the link.
 *
 * Email off (MAIL_ENABLED=false): no link can arrive, so every account is treated as one without an email: an ordinary
 * account takes the two-person path (CEO / Deputy CEO approval → a one-time password shown in the app); a sensitive one
 * is reset on the server only (php artisan identity:reset-password).
 */
final readonly class IssueTemporaryPassword
{
    public function __construct(
        private TemporaryPasswordGenerator $passwords,
        private AuthTokens $tokens,
        private AuditLogger $audit,
        private SubmitTwoPersonRequest $twoPerson,
    ) {}

    /**
     * V7: re-checked under a row lock on the target (its roles as they are now); sensitive accounts notify the CEO and
     * Deputy CEO (V9). $actor null = a system caller (e.g. account creation), no rule applies.
     *
     * @return array{user: User, temporary_password: string|null, sent: bool, request?: PasswordResetRequest}
     *
     * @throws ValidationException a throttled / blocked link, or a reset request already pending
     */
    public function handle(User $user, ?User $actor = null): array
    {
        return DB::transaction(function () use ($user, $actor): array {
            $locked = User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();

            if ($actor !== null && ! AccountAuthority::may($actor->refresh(), $locked)) {
                throw new AuthorizationException;
            }

            $sensitive = RoleGrantGuard::protectedChanges([], array_values(array_filter($locked->getRoleNames()->all(), is_string(...))))['added'];

            // H-01 (G-03): a readable password only for a BRAND-NEW ordinary account: never logged in and still on the
            // initial temporary password it was created with. Every other account gets a reset link at its own address.
            if ($sensitive !== [] || ! self::isBrandNew($locked)) {
                // H-01 option B: no email (or email off) → two people: a pending request the CEO / Deputy CEO approves.
                if (! MailSwitch::enabled() || $locked->email === null || $locked->email === '') {
                    // H-29 (owner): a SENSITIVE account without an email never takes the approval path (the approver
                    // would read a one-time password of an HR / admin / executive account): it gets an email on the
                    // server (identity:change-email) and then a reset link.
                    if ($sensitive !== []) {
                        throw ValidationException::withMessages(['user' => __(MailSwitch::enabled() ? 'identity.sensitive_needs_email' : 'identity.sensitive_reset_on_server')]);
                    }

                    if ($actor !== null) {
                        return $this->requestApproval($locked, $actor);
                    }
                }

                return $this->sendLink($locked, $sensitive, $actor);
            }

            $temporaryPassword = $this->passwords->generate();

            $locked->forceFill(['password' => $temporaryPassword, 'must_change_password' => false])->save(); // V36
            $this->tokens->revokeAll($locked);

            $this->audit->record(AuditAction::TemporaryPasswordIssued, $locked, meta: ['reason' => 'issued_by_admin']);

            // The user is told (in-app + email), so a password issued behind their back never goes unnoticed.
            TemporaryPasswordIssued::dispatch($locked->id, $actor?->id);

            return ['user' => $locked->load(['roles', 'employee']), 'temporary_password' => $temporaryPassword, 'sent' => false];
        });
    }

    /** @return array{user: User, temporary_password: null, sent: false, request: PasswordResetRequest} */
    private function requestApproval(User $account, User $requester): array
    {
        $request = $this->twoPerson->handle($account, $requester, PasswordResetRequestKind::Reset);

        return ['user' => $account->load(['roles', 'employee']), 'temporary_password' => null, 'sent' => false, 'request' => $request];
    }

    /**
     * H-01: a BRAND-NEW account, the only one that gets a readable password without the CEO / Deputy step: it never
     * signed in (no last_login_at, no login_succeeded row), its current password was issued by the system (a
     * temporary_password_issued row: account creation, HR import, temporary password, approved reset) and its holder
     * never set one of their own. Any other account (used, or not created by the system) goes through the link or the
     * two-person request, whatever its password history. V36: replaces must_change_password (always false now), which
     * the system alone set; never "has not changed the password", since nobody is forced to change it any more.
     */
    public static function isBrandNew(User $account): bool
    {
        if ($account->last_login_at !== null || $account->hasSetOwnPassword()) {
            return false;
        }

        $rows = AuditLog::query()->where('subject_id', $account->id);

        // The legacy flag (set only by the system, false on every row since the V36 migration) still counts as the mark.
        return ! (clone $rows)->where('action', AuditAction::LoginSucceeded)->exists()
            && ($account->must_change_password || (clone $rows)->where('action', AuditAction::TemporaryPasswordIssued)->exists());
    }

    /**
     * @param  list<string>  $sensitive  empty for an ordinary account
     * @return array{user: User, temporary_password: null, sent: true}
     */
    private function sendLink(User $account, array $sensitive, ?User $actor): array
    {
        if (! MailSwitch::enabled() || $account->email === null || $account->email === '') {
            throw ValidationException::withMessages(['user' => __('identity.reset_link_needs_email')]);
        }

        if (EmailChange::resetBlocked($account)) {
            throw ValidationException::withMessages(['user' => __('identity.reset_blocked_recent_email_change')]);
        }

        $status = Password::broker()->sendResetLink(['email' => $account->email, 'is_active' => true]);

        if ($status !== Password::RESET_LINK_SENT) {
            throw ValidationException::withMessages(['user' => __($status === Password::RESET_THROTTLED ? 'passwords.throttled' : 'identity.reset_link_not_sent')]);
        }

        $this->audit->record(AuditAction::TemporaryPasswordIssued, $account, meta: ['reason' => 'reset_link_sent']);

        if ($sensitive !== []) {
            SensitivePasswordIssued::dispatch($account->id, $sensitive, $actor?->id);
        }

        return ['user' => $account->load(['roles', 'employee']), 'temporary_password' => null, 'sent' => true];
    }
}
