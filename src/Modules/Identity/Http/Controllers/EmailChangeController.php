<?php

declare(strict_types=1);

namespace Modules\Identity\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Modules\Identity\Http\Requests\ConfirmEmailChangeRequest;
use Modules\Identity\Services\EmailChange;

final class EmailChangeController
{
    /**
     * Confirm a login-email change.
     *
     * G-41: an email change takes effect only here, with the token from the link sent to the NEW address (valid 24 h).
     * The account and the employee record switch to the new address and every session is signed out; reset links
     * stay blocked for 72 h. Unknown, used or expired token → 422 on `token`.
     *
     * @unauthenticated
     */
    public function confirm(ConfirmEmailChangeRequest $request, EmailChange $emailChange): JsonResponse
    {
        $emailChange->confirm($request->string('token')->toString());

        return response()->json(['message' => __('identity.email_changed')]);
    }
}
