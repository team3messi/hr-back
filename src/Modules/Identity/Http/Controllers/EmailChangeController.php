<?php

declare(strict_types=1);

namespace Modules\Identity\Http\Controllers;

use Illuminate\Http\JsonResponse;
use LogicException;
use Modules\Identity\Http\Requests\ConfirmEmailChangeRequest;
use Modules\Identity\Services\EmailChange;
use Modules\Identity\Services\EmailMask;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;

final class EmailChangeController
{
    /**
     * Confirm a login-email change.
     *
     * G-41: an email change takes effect only here, with the token from the link sent to the NEW address (valid 24 h).
     * The account and the employee record switch to the new address and every session is signed out; reset links
     * stay blocked for 72 h. Unknown, used or expired token → 422 on `token`.
     *
     * B1-2: answers a machine code and the new address MASKED (first character, `***@`, the domain), plus the localized
     * `message`.
     *
     * @unauthenticated
     *
     * @throws TooManyRequestsHttpException more than 6 attempts a minute
     */
    public function confirm(ConfirmEmailChangeRequest $request, EmailChange $emailChange): JsonResponse
    {
        $email = $emailChange->confirm($request->string('token')->toString())->email
            ?? throw new LogicException('A confirmed email change left the account without an email.');

        return response()->json([
            /** @var array{code: 'email_confirmed', email_masked: string} */
            'data' => ['code' => 'email_confirmed', 'email_masked' => EmailMask::mask($email)],
            /**
             * The confirmation text, in the request language.
             *
             * @var string
             */
            'message' => __('identity.email_changed'),
        ]);
    }
}
