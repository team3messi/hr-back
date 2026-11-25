<?php

declare(strict_types=1);

namespace Modules\Identity\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Validation\ValidationException;
use Modules\Identity\Actions\ResetPassword;
use Modules\Identity\Actions\SendPasswordResetLink;
use Modules\Identity\Http\Requests\ForgotPasswordRequest;
use Modules\Identity\Http\Requests\ResetPasswordRequest;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;

/**
 * @tags Auth
 */
final class PasswordResetController
{
    /**
     * Request a password-reset link.
     *
     * Emails a reset link to an active account with this email. Always returns the same 200 response,
     * whether or not such an account exists. Users without an email ask HR for a temporary password.
     * When email is switched off (MAIL_ENABLED=false): 422 on `email` for every address ("contact HR"), still
     * throttled; HR resets the password in the app instead.
     *
     * @unauthenticated
     *
     * @throws TooManyRequestsHttpException more than 6 attempts a minute
     * @throws ValidationException email is switched off
     */
    public function forgot(ForgotPasswordRequest $request, SendPasswordResetLink $sendLink): JsonResponse
    {
        $sendLink->handle($request->string('email')->toString());

        return response()->json([
            /**
             * In the request language.
             *
             * @var string
             */
            'message' => __('identity.reset_link_sent'),
        ]);
    }

    /**
     * Reset the password.
     *
     * Sets a new password using the token from the emailed link and logs out
     * every device. Invalid or expired token → 422 on `email`.
     *
     * @unauthenticated
     *
     * @throws TooManyRequestsHttpException more than 6 attempts a minute
     */
    public function reset(ResetPasswordRequest $request, ResetPassword $resetPassword): JsonResponse
    {
        $resetPassword->handle(
            $request->string('email')->toString(),
            $request->string('token')->toString(),
            $request->string('password')->toString(),
        );

        return response()->json([
            /**
             * In the request language.
             *
             * @var string
             */
            'message' => __('identity.password_reset'),
        ]);
    }
}
