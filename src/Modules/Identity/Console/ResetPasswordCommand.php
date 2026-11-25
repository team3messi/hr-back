<?php

declare(strict_types=1);

namespace Modules\Identity\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Modules\Identity\Enums\PasswordResetRequestStatus;
use Modules\Identity\Events\SensitivePasswordIssued;
use Modules\Identity\Events\TemporaryPasswordIssued;
use Modules\Identity\Models\PasswordResetRequest;
use Modules\Identity\Models\User;
use Modules\Identity\Services\AuthTokens;
use Modules\Identity\Services\RoleGrantGuard;
use Modules\Identity\Services\TemporaryPasswordGenerator;
use Modules\Shared\Enums\AuditAction;
use Modules\Shared\Services\AuditLogger;

/**
 * Email off (MAIL_ENABLED=false): the server-side password reset, the only one for a ceo / deputy_ceo / hr /
 * system_admin account (any active account works). Prints a one-time password ONCE (never stored readable; no forced
 * change, V36), signs the account out everywhere, cancels its pending two-person requests, audits the reset
 * (via=console) and tells the holder in-app; a sensitive account's reset also notifies the CEO and the Deputy CEO (V9).
 * An unknown or disabled account gets the same generic refusal.
 */
final class ResetPasswordCommand extends Command
{
    protected $signature = 'identity:reset-password {email : The account e-mail}';

    protected $description = 'Reset an account password on the server and print a one-time password once; audited';

    public function handle(TemporaryPasswordGenerator $passwords, AuthTokens $tokens, AuditLogger $audit): int
    {
        $email = mb_strtolower(trim((string) $this->argument('email')));

        $result = DB::transaction(function () use ($email, $passwords, $tokens, $audit): ?array {
            $user = User::query()->whereRaw('lower(email) = ?', [$email])->where('is_active', true)->lockForUpdate()->first();

            if (! $user instanceof User) {
                return null;
            }

            $password = $passwords->generate();
            $user->forceFill(['password' => $password, 'must_change_password' => false])->save(); // V36
            $tokens->revokeAll($user);

            PasswordResetRequest::query()->where('user_id', $user->id)
                ->where('status', PasswordResetRequestStatus::Pending)
                ->update(['status' => PasswordResetRequestStatus::Cancelled, 'updated_at' => now()]);

            $audit->record(AuditAction::TemporaryPasswordIssued, $user, meta: ['reason' => 'server_reset', 'via' => 'console']);

            $sensitive = RoleGrantGuard::protectedChanges([], array_values(array_filter($user->getRoleNames()->all(), is_string(...))))['added'];
            TemporaryPasswordIssued::dispatch($user->id, null);

            if ($sensitive !== []) {
                SensitivePasswordIssued::dispatch($user->id, $sensitive, null);
            }

            return ['email' => (string) $user->email, 'password' => $password];
        });

        if ($result === null) {
            $this->error('No active account with that e-mail.');

            return self::FAILURE;
        }

        $this->info("One-time password for {$result['email']} (shown once; give it to the holder in person):");
        $this->line($result['password']);
        $this->info('The account was signed out everywhere.');

        return self::SUCCESS;
    }
}
