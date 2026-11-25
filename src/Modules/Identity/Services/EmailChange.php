<?php

declare(strict_types=1);

namespace Modules\Identity\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Modules\Employees\Models\Employee;
use Modules\Identity\Events\SensitiveAccountChanged;
use Modules\Identity\Models\User;
use Modules\Identity\Notifications\ConfirmEmailChange;
use Modules\Identity\Notifications\EmailChangeRequestedNotice;
use Modules\Shared\Enums\AuditAction;
use Modules\Shared\Services\AuditLogger;
use Modules\Shared\Services\MailSwitch;

/**
 * G-41 (owner): an email change on an account can't hand the account to whoever controls the new address.
 * 1. request(): nothing changes yet. The new address is kept as PENDING, the OLD address is told, and a one-time link
 *    (24 h; only its sha256 is stored) goes to the NEW address.
 * 2. confirm(): the link's token applies the change to the login account AND the employee record, records
 *    email_changed_at (reset links are blocked for 72 h after it) and signs the account out everywhere.
 * No email service (client, MAIL_ENABLED=false): nothing could be confirmed, so request() applies the change at once (step 2 without
 * the link; audited with mail_disabled). The takeover above needs an emailed reset link, which is never sent then.
 * Sensitive accounts (ceo, deputy_ceo, hr, system_admin) only reach this through the server command
 * identity:change-email (the API refuses them); their confirmed change notifies the CEO and the Deputy CEO (V9).
 */
final readonly class EmailChange
{
    public const int LINK_HOURS = 24;

    public const int RESET_BLOCK_HOURS = 72;

    public function __construct(private AuditLogger $audit, private AuthTokens $tokens) {}

    /** True while reset links to this account are blocked after a recent email change. */
    public static function resetBlocked(User $user): bool
    {
        return $user->email_changed_at !== null && $user->email_changed_at->gt(now()->subHours(self::RESET_BLOCK_HOURS));
    }

    /**
     * @param  string  $via  api | console (audit meta)
     *
     * @throws ValidationException the address is used by another account or employee
     */
    public function request(User $user, string $newEmail, string $via): void
    {
        DB::transaction(function () use ($user, $newEmail, $via): void {
            $locked = User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();

            if (strcasecmp((string) $locked->email, $newEmail) === 0) {
                $locked->forceFill(['pending_email' => null, 'pending_email_token_hash' => null, 'pending_email_expires_at' => null])->save();

                return;
            }

            $this->assertFree($locked, $newEmail);

            // No email service (MAIL_ENABLED=false): nothing could be confirmed, so the change applies at once. The
            // G-41 takeover (a reset link to the new address) can't happen while no email is ever sent.
            if (! MailSwitch::enabled()) {
                $this->apply($locked, $newEmail, ['email_change' => 'applied', 'via' => $via, 'mail_disabled' => true], null);

                return;
            }

            $token = Str::random(64);
            $locked->forceFill([
                'pending_email' => $newEmail,
                'pending_email_token_hash' => hash('sha256', $token),
                'pending_email_expires_at' => now()->addHours(self::LINK_HOURS),
            ])->save();

            $this->audit->record(AuditAction::Updated, $locked, new: ['pending_email' => $newEmail], meta: ['email_change' => 'requested', 'via' => $via]);

            $locale = $locked->locale;
            if ($locked->email !== null && $locked->email !== '') {
                Notification::route('mail', $locked->email)->notify(new EmailChangeRequestedNotice($newEmail, $locale));
            }
            Notification::route('mail', $newEmail)->notify(new ConfirmEmailChange($token, $locale));
        });
    }

    /**
     * Applies a pending change from the token the NEW address received.
     *
     * @throws ValidationException an unknown, used or expired token, or the address got taken meanwhile
     */
    public function confirm(string $token): User
    {
        return DB::transaction(function () use ($token): User {
            $user = User::query()->where('pending_email_token_hash', hash('sha256', $token))->lockForUpdate()->first();

            if (! $user instanceof User || $user->pending_email === null
                || $user->pending_email_expires_at === null || $user->pending_email_expires_at->isPast()) {
                throw ValidationException::withMessages(['token' => __('identity.email_change_token_invalid')]);
            }

            $newEmail = $user->pending_email;
            $this->assertFree($user, $newEmail, 'token');

            return $this->apply($user, $newEmail, ['email_change' => 'confirmed'], $user->id);
        });
    }

    /**
     * Applies the new address to the login account AND the employee record, records email_changed_at (reset links
     * are blocked for 72 h), signs the account out everywhere, audits it and tells the CEO / Deputy for a sensitive
     * account. Inside the caller's transaction, on a locked row.
     *
     * @param  array<string, string|bool>  $meta
     */
    private function apply(User $user, string $newEmail, array $meta, ?string $actorUserId): User
    {
        $old = $user->email;
        $user->forceFill([
            'email' => $newEmail,
            'email_changed_at' => now(),
            'pending_email' => null,
            'pending_email_token_hash' => null,
            'pending_email_expires_at' => null,
        ])->save();

        if ($user->employee_id !== null) {
            Employee::query()->whereKey($user->employee_id)->firstOrFail()->forceFill(['email' => $newEmail])->save();
        }

        $this->tokens->revokeAll($user); // whoever was signed in before the change is signed out

        $this->audit->record(AuditAction::Updated, $user, old: ['email' => $old], new: ['email' => $newEmail], meta: $meta, actorUserId: $actorUserId);

        $sensitive = RoleGrantGuard::protectedChanges([], array_values(array_filter($user->getRoleNames()->all(), is_string(...))))['added'];
        if ($sensitive !== []) {
            SensitiveAccountChanged::dispatch($user->id, SensitiveAccountChanged::EMAIL_CHANGED, $sensitive, null);
        }

        return $user;
    }

    /** @throws ValidationException */
    private function assertFree(User $user, string $email, string $field = 'email'): void
    {
        $taken = User::query()->whereKeyNot($user->id)->whereRaw('lower(email) = lower(?)', [$email])->exists()
            || Employee::query()->withTrashed()->when($user->employee_id !== null, fn ($q) => $q->whereKeyNot($user->employee_id))
                ->whereRaw('lower(email) = lower(?)', [$email])->exists();

        if ($taken) {
            throw ValidationException::withMessages([$field => __('validation.unique', ['attribute' => 'email'])]);
        }
    }
}
