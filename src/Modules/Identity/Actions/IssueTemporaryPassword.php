<?php

declare(strict_types=1);

namespace Modules\Identity\Actions;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use Illuminate\Validation\ValidationException;
use Modules\Identity\Events\SensitivePasswordIssued;
use Modules\Identity\Models\User;
use Modules\Identity\Services\AccountAuthority;
use Modules\Identity\Services\AuthTokens;
use Modules\Identity\Services\RoleGrantGuard;
use Modules\Identity\Services\TemporaryPasswordGenerator;
use Modules\Shared\Enums\AuditAction;
use Modules\Shared\Services\AuditLogger;

/**
 * Replaces a user's password with a generated temporary one (shown once), forces a change at
 * next login and logs out every device. A disabled account stays disabled (Q6).
 *
 * Review fix (two-person rule): a SENSITIVE account (ceo, deputy_ceo, hr, system_admin) never gets a password the
 * issuer can read (the CEO could otherwise log in as the Deputy and decide about himself). Instead the reset link
 * is emailed to the account's OWN address; its password is unchanged until its holder uses the link.
 */
final readonly class IssueTemporaryPassword
{
    public function __construct(
        private TemporaryPasswordGenerator $passwords,
        private AuthTokens $tokens,
        private AuditLogger $audit,
    ) {}

    /**
     * V7: re-checked under a row lock on the target (its roles as they are now); sensitive accounts notify the CEO and
     * Deputy CEO (V9). $actor null = a system caller (e.g. account creation), no rule applies.
     *
     * @return array{user: User, temporary_password: string|null, sent: bool}
     *
     * @throws ValidationException a sensitive account without an email address, or a throttled link
     */
    public function handle(User $user, ?User $actor = null): array
    {
        return DB::transaction(function () use ($user, $actor): array {
            $locked = User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();

            if ($actor !== null && ! AccountAuthority::may($actor->refresh(), $locked)) {
                throw new AuthorizationException;
            }

            $sensitive = RoleGrantGuard::protectedChanges([], array_values(array_filter($locked->getRoleNames()->all(), is_string(...))))['added'];

            if ($sensitive !== []) {
                return $this->sendLink($locked, $sensitive, $actor);
            }

            $temporaryPassword = $this->passwords->generate();

            $locked->forceFill(['password' => $temporaryPassword, 'must_change_password' => true])->save();
            $this->tokens->revokeAll($locked);

            $this->audit->record(AuditAction::TemporaryPasswordIssued, $locked, meta: ['reason' => 'issued_by_admin']);

            return ['user' => $locked->load(['roles', 'employee']), 'temporary_password' => $temporaryPassword, 'sent' => false];
        });
    }

    /**
     * @param  list<string>  $sensitive
     * @return array{user: User, temporary_password: null, sent: true}
     */
    private function sendLink(User $account, array $sensitive, ?User $actor): array
    {
        if ($account->email === null || $account->email === '') {
            throw ValidationException::withMessages(['user' => __('identity.reset_link_needs_email')]);
        }

        $status = Password::broker()->sendResetLink(['email' => $account->email, 'is_active' => true]);

        if ($status !== Password::RESET_LINK_SENT) {
            throw ValidationException::withMessages(['user' => __($status === Password::RESET_THROTTLED ? 'passwords.throttled' : 'identity.reset_link_not_sent')]);
        }

        $this->audit->record(AuditAction::TemporaryPasswordIssued, $account, meta: ['reason' => 'reset_link_sent']);
        SensitivePasswordIssued::dispatch($account->id, $sensitive, $actor?->id);

        return ['user' => $account->load(['roles', 'employee']), 'temporary_password' => null, 'sent' => true];
    }
}
