<?php

declare(strict_types=1);

namespace Modules\Identity\Providers;

use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use Laravel\Sanctum\PersonalAccessToken;
use Laravel\Sanctum\Sanctum;
use Modules\Identity\Models\User;
use Modules\Identity\Policies\UserPolicy;
use Modules\Shared\Providers\ModuleServiceProvider;

final class IdentityServiceProvider extends ModuleServiceProvider
{
    /** Tokens expire after this many days without use (agreed Q12). */
    public const int TOKEN_INACTIVITY_DAYS = 30;

    public function boot(): void
    {
        parent::boot();

        Gate::policy(User::class, UserPolicy::class);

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

    /** Rejects tokens unused for 30 days and tokens of disabled accounts. */
    private static function tokenIsUsable(PersonalAccessToken $token): bool
    {
        $lastActivity = $token->last_used_at ?? $token->created_at;

        if (! $lastActivity instanceof Carbon || $lastActivity->lt(now()->subDays(self::TOKEN_INACTIVITY_DAYS))) {
            return false;
        }

        $user = $token->tokenable;

        return $user instanceof User && $user->is_active;
    }
}
