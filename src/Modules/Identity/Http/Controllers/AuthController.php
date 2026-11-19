<?php

declare(strict_types=1);

namespace Modules\Identity\Http\Controllers;

use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Identity\Actions\ChangePassword;
use Modules\Identity\Actions\Login;
use Modules\Identity\Actions\Logout;
use Modules\Identity\Http\Requests\ChangePasswordRequest;
use Modules\Identity\Http\Requests\LoginRequest;
use Modules\Identity\Http\Resources\AuthUserResource;
use Modules\Identity\Http\Resources\LoginResource;
use Modules\Identity\Models\User;

/**
 * @tags Auth
 */
final class AuthController
{
    /**
     * Log in.
     *
     * Log in with an email address or an employee number plus password. Returns a Bearer token.
     * Every failure (unknown login, wrong password, disabled account) returns the same 422 message.
     * After 5 failed attempts within a minute for the same login and IP, returns 429.
     * When `user.must_change_password` is true, only the auth endpoints work until the password is changed.
     *
     * @unauthenticated
     *
     * @response LoginResource
     *
     * @throws ThrottleRequestsException 429 after 5 failed attempts within a minute for the same login and IP.
     */
    public function login(LoginRequest $request, Login $login): LoginResource
    {
        return new LoginResource($login->handle(
            $request->string('login')->toString(),
            $request->string('password')->toString(),
            (string) $request->ip(),
        ));
    }

    /**
     * Log out (this device).
     *
     * Revokes the token used for this request.
     */
    public function logout(Request $request, Logout $logout): JsonResponse
    {
        $logout->handle($this->user($request));

        return response()->json(['message' => __('identity.logged_out')]);
    }

    /**
     * Log out from all devices.
     *
     * Revokes every token of the current user, including this one.
     */
    public function logoutAll(Request $request, Logout $logout): JsonResponse
    {
        $logout->handle($this->user($request), allDevices: true);

        return response()->json(['message' => __('identity.logged_out')]);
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
     * Requires the current password. Clears `must_change_password` and logs out every OTHER device;
     * the current token stays valid.
     */
    public function changePassword(ChangePasswordRequest $request, ChangePassword $changePassword): JsonResponse
    {
        $changePassword->handle($this->user($request), $request->string('password')->toString());

        return response()->json(['message' => __('identity.password_changed')]);
    }

    private function user(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        return $user;
    }
}
