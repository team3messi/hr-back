<?php

declare(strict_types=1);

namespace Modules\Identity\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Modules\Identity\Models\User;
use Modules\Identity\Services\AuthTokens;
use Symfony\Component\HttpFoundation\Response;

/**
 * Alias `account.usable`. Use after `auth:sanctum` on every protected endpoint except the
 * auth endpoints a user needs before changing their temporary password (me, change-password, logout).
 *
 * - Disabled account → 403 `account_disabled` (and its access and refresh tokens are revoked).
 * - Temporary password not yet changed → 403 `password_change_required`.
 */
final readonly class EnsureAccountIsUsable
{
    public function __construct(private AuthTokens $tokens) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user instanceof User) {
            return $next($request);
        }

        if (! $user->is_active) {
            $this->tokens->revokeAll($user);

            return response()->json([
                'message' => __('identity.account_disabled'),
                'code' => 'account_disabled',
            ], Response::HTTP_FORBIDDEN);
        }

        if ($user->must_change_password) {
            return response()->json([
                'message' => __('identity.password_change_required'),
                'code' => 'password_change_required',
            ], Response::HTTP_FORBIDDEN);
        }

        return $next($request);
    }
}
