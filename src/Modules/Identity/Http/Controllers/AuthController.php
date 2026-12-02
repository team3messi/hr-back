<?php

declare(strict_types=1);

namespace Modules\Identity\Http\Controllers;

use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Identity\Actions\ChangeMyEmail;
use Modules\Identity\Actions\ChangePassword;
use Modules\Identity\Actions\Login;
use Modules\Identity\Actions\Logout;
use Modules\Identity\Actions\RefreshSession;
use Modules\Identity\Actions\UpdateLocale;
use Modules\Identity\Exceptions\InvalidRefreshToken;
use Modules\Identity\Http\Requests\ChangeMyEmailRequest;
use Modules\Identity\Http\Requests\ChangePasswordRequest;
use Modules\Identity\Http\Requests\LoginRequest;
use Modules\Identity\Http\Requests\UpdateLocaleRequest;
use Modules\Identity\Http\Resources\AuthUserResource;
use Modules\Identity\Http\Resources\LoginResource;
use Modules\Identity\Models\User;
use Modules\Identity\Services\RefreshCookie;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;

/**
 * @tags Auth
 */
final class AuthController
{
    /**
     * Log in.
     *
     * Log in with an email address or an employee number plus password. Returns a short-lived access token
     * (`expires_in` seconds, 15 minutes by default) to send as `Authorization: Bearer <token>`.
     *
     * Also sets the refresh cookie (the browser keeps it; JavaScript cannot read it):
     * `Set-Cookie: hr_refresh_token=<random>; Max-Age=2592000; Path=/api/v1/auth; Secure; HttpOnly; SameSite=Strict`.
     * Call `POST auth/refresh` with `credentials: 'include'` to get a new access token. The session ends after
     * 30 days without a refresh.
     *
     * Every failure (unknown login, wrong password, disabled account) returns the same 422 message.
     * After 5 failed attempts within a minute for the same login and IP, returns 429.
     * V36: no forced password change; `user.must_change_password` is deprecated and always false.
     *
     * @unauthenticated
     *
     * @response LoginResource
     *
     * @throws ThrottleRequestsException 429 after 5 failed attempts within a minute for the same login and IP.
     */
    public function login(LoginRequest $request, Login $login, RefreshCookie $cookie): JsonResponse
    {
        $session = $login->handle(
            $request->string('login')->toString(),
            $request->string('password')->toString(),
            (string) $request->ip(),
            $request->userAgent(),
            $this->statedLocale($request),
        );

        return (new LoginResource($session))->response()->withCookie($cookie->make($session['refresh_token']));
    }

    /**
     * Refresh the access token.
     *
     * No Bearer token: authenticated by the `hr_refresh_token` cookie only (send the request with
     * `credentials: 'include'`). Returns a new access token (same body as login) and ROTATES the refresh
     * cookie: the old cookie value stops working and a new `Set-Cookie: hr_refresh_token=...` is sent.
     *
     * Returns 401 (and deletes the cookie) when the cookie is missing, unknown, revoked (logout, password
     * change on another device, password reset), unused for 30 days, or the account is disabled. Sending an
     * already-rotated (copied) refresh token revokes the whole session on every device that shares it.
     * Limited to 30 requests per minute per IP (429).
     *
     * @unauthenticated
     *
     * @response LoginResource
     *
     * @throws InvalidRefreshToken 401 when the refresh cookie is missing, invalid, expired or revoked.
     * @throws ThrottleRequestsException 429 after 30 requests within a minute from the same IP.
     */
    public function refresh(Request $request, RefreshSession $refresh, RefreshCookie $cookie): JsonResponse
    {
        $session = $refresh->handle($cookie->read($request), (string) $request->ip(), $request->userAgent());

        return (new LoginResource($session))->response()->withCookie($cookie->make($session['refresh_token']));
    }

    /**
     * Log out (this device).
     *
     * Works with the Bearer token, with only the `hr_refresh_token` cookie (send with `credentials: 'include'`;
     * e.g. when the access token has already expired), or both. Revokes this device's session (access token
     * and refresh cookie) and deletes the cookie (`Set-Cookie` with an expiry in the past).
     * Returns 401 when there is neither a valid Bearer token nor a known refresh cookie.
     *
     * @throws InvalidRefreshToken 401 without a valid Bearer token or refresh cookie.
     * @throws ThrottleRequestsException 429 after 30 requests within a minute from the same IP.
     */
    public function logout(Request $request, Logout $logout, RefreshCookie $cookie): JsonResponse
    {
        $user = $request->user('sanctum');

        $logout->handle($user instanceof User ? $user : null, $cookie->read($request));

        return response()->json([
            /**
             * In the request language.
             *
             * @var string
             */
            'message' => __('identity.logged_out'),
        ])->withCookie($cookie->forget());
    }

    /**
     * Log out from all devices.
     *
     * Revokes every access token and refresh session of the current user, including this one, and
     * deletes the `hr_refresh_token` cookie.
     */
    public function logoutAll(Request $request, Logout $logout, RefreshCookie $cookie): JsonResponse
    {
        $logout->handle($this->user($request), allDevices: true);

        return response()->json([
            /**
             * In the request language.
             *
             * @var string
             */
            'message' => __('identity.logged_out'),
        ])->withCookie($cookie->forget());
    }

    /**
     * Current user.
     *
     * The logged-in user with roles, effective permissions, employee summary (or null) and the IDs of
     * every department they manage (including sub-departments). Works before the temporary password is changed.
     */
    public function me(Request $request): AuthUserResource
    {
        return new AuthUserResource($this->user($request)->load(['employee.department', 'employee.jobTitle']));
    }

    /**
     * Change own password.
     *
     * Requires the current password. Ends EVERY session, including this
     * device's old access token and refresh cookie, then starts a new session for this device: the response
     * has the same body as login (new access token) and sets a new `hr_refresh_token` cookie. Replace the
     * stored access token with the new one. Every other device is logged out.
     *
     * @response LoginResource
     *
     * @throws TooManyRequestsHttpException more than 6 attempts a minute
     */
    public function changePassword(ChangePasswordRequest $request, ChangePassword $changePassword, RefreshCookie $cookie): JsonResponse
    {
        $session = $changePassword->handle(
            $this->user($request),
            $request->string('password')->toString(),
            (string) $request->ip(),
            $request->userAgent(),
        );

        return (new LoginResource($session))->response()->withCookie($cookie->make($session['refresh_token']));
    }

    /**
     * Change my email.
     *
     * Your own login email (V49), with your current password. With the email service on, nothing changes until the
     * link sent to the NEW address is used (`status: confirmation_sent`). Without it the change applies at once
     * (`status: applied`): every session ends and this device gets a new one (new access `token` and refresh
     * cookie). 422 for a wrong password or an address already in use.
     *
     * @response array{data: array{status: 'applied'|'confirmation_sent', token: string|null}}
     *
     * @throws TooManyRequestsHttpException too many wrong passwords
     */
    public function changeEmail(ChangeMyEmailRequest $request, ChangeMyEmail $change, RefreshCookie $cookie): JsonResponse
    {
        $session = $change->handle(
            $this->user($request),
            $request->string('email')->toString(),
            (string) $request->ip(),
            $request->userAgent(),
        );

        $response = response()->json(['data' => [
            'status' => $session === null ? 'confirmation_sent' : 'applied',
            'token' => $session['token'] ?? null,
        ]]);

        return $session === null ? $response : $response->withCookie($cookie->make($session['refresh_token']));
    }

    /**
     * Set my language.
     *
     * The language of emails and in-app notifications sent to me (`ar` or `en`). Login also saves it from the
     * `Accept-Language` header when the header names `ar` or `en`.
     */
    public function updateLocale(UpdateLocaleRequest $request, UpdateLocale $updateLocale): AuthUserResource
    {
        $user = $updateLocale->handle($this->user($request), $request->string('locale')->toString());

        return new AuthUserResource($user->load(['employee.department', 'employee.jobTitle']));
    }

    /** The locale the client asked for in Accept-Language (ar / en), or null when it named none of them. */
    private function statedLocale(Request $request): ?string
    {
        $header = $request->headers->get('Accept-Language');

        if (! is_string($header) || trim($header) === '') {
            return null;
        }

        $supported = config()->array('hr.supported_locales');
        $named = array_filter($request->getLanguages(), fn (string $language): bool => in_array(strtolower(substr($language, 0, 2)), $supported, true));

        return $named === [] ? null : app()->getLocale();
    }

    private function user(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        return $user;
    }
}
