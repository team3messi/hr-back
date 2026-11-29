<?php

declare(strict_types=1);

namespace Modules\Identity\Providers;

use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Laravel\Sanctum\PersonalAccessToken;
use Laravel\Sanctum\Sanctum;
use Modules\Identity\Console\ChangeEmailCommand;
use Modules\Identity\Console\CreateFirstHrCommand;
use Modules\Identity\Console\GrantRoleCommand;
use Modules\Identity\Console\ResetPasswordCommand;
use Modules\Identity\Console\RevokeRoleCommand;
use Modules\Identity\Console\SyncRoleDefaultsCommand;
use Modules\Identity\Events\AccountStatusChanged;
use Modules\Identity\Events\PasswordResetDecided;
use Modules\Identity\Events\PasswordResetRequested;
use Modules\Identity\Events\ProtectedRolesChanged;
use Modules\Identity\Events\SensitiveAccountChanged;
use Modules\Identity\Events\SensitivePasswordIssued;
use Modules\Identity\Events\SensitivePermissionsChanged;
use Modules\Identity\Events\TemporaryPasswordIssued;
use Modules\Identity\Listeners\NotifyAccountStatusChanged;
use Modules\Identity\Listeners\NotifyPasswordResetRequests;
use Modules\Identity\Listeners\NotifyProtectedRolesChanged;
use Modules\Identity\Listeners\NotifySensitiveIdentityChanges;
use Modules\Identity\Models\User;
use Modules\Identity\Policies\UserPolicy;
use Modules\Shared\Providers\ModuleServiceProvider;

final class IdentityServiceProvider extends ModuleServiceProvider
{
    public function boot(): void
    {
        parent::boot();

        Gate::policy(User::class, UserPolicy::class);
        Event::listen(ProtectedRolesChanged::class, NotifyProtectedRolesChanged::class);
        Event::listen(AccountStatusChanged::class, NotifyAccountStatusChanged::class);
        Event::listen(SensitivePermissionsChanged::class, [NotifySensitiveIdentityChanges::class, 'permissions']);
        Event::listen(SensitivePasswordIssued::class, [NotifySensitiveIdentityChanges::class, 'password']);
        Event::listen(SensitiveAccountChanged::class, [NotifySensitiveIdentityChanges::class, 'account']);
        Event::listen(TemporaryPasswordIssued::class, [NotifySensitiveIdentityChanges::class, 'temporaryPassword']);
        Event::listen(PasswordResetRequested::class, [NotifyPasswordResetRequests::class, 'submitted']);
        Event::listen(PasswordResetDecided::class, [NotifyPasswordResetRequests::class, 'decided']);

        if ($this->app->runningInConsole()) {
            $this->commands([CreateFirstHrCommand::class, GrantRoleCommand::class, RevokeRoleCommand::class, ChangeEmailCommand::class, ResetPasswordCommand::class, SyncRoleDefaultsCommand::class]);
        }

        Sanctum::authenticateAccessTokensUsing(
            fn (PersonalAccessToken $token, bool $isValid): bool => $isValid && self::tokenIsUsable($token),
        );

        ResetPassword::createUrlUsing(function (mixed $notifiable, string $token): string {
            $email = $notifiable instanceof User ? (string) $notifiable->email : '';

            return config()->string('hr.frontend_url')
                .config()->string('hr.password_reset_path')
                .'?'.http_build_query(['token' => $token, 'email' => $email]);
        });
    }

    protected function modulePath(): string
    {
        return dirname(__DIR__);
    }

    /**
     * Rejects access tokens of disabled accounts and tokens at or after their `expires_at` (Sanctum
     * itself still accepts a token at the exact expiry second). Access tokens live
     * `hr.auth.access_token_minutes`; the refresh cookie keeps the session alive.
     */
    private static function tokenIsUsable(PersonalAccessToken $token): bool
    {
        if ($token->expires_at !== null && ! $token->expires_at->isFuture()) {
            return false;
        }

        $user = $token->tokenable;

        return $user instanceof User && $user->is_active;
    }
}
