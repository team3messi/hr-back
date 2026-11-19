<?php

declare(strict_types=1);

namespace Modules\Identity\Exceptions;

use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\JsonResponse;
use Modules\Identity\Services\RefreshCookie;
use Symfony\Component\HttpFoundation\Response;

/** 401 from auth/refresh. Normally also deletes the refresh cookie in the browser. */
final class InvalidRefreshToken extends AuthenticationException
{
    public function __construct(private readonly bool $forgetCookie = true)
    {
        parent::__construct('Invalid refresh token.');
    }

    public function render(): JsonResponse
    {
        $response = response()->json(['message' => __('identity.refresh_invalid')], Response::HTTP_UNAUTHORIZED);

        if ($this->forgetCookie) {
            $response->withCookie(app(RefreshCookie::class)->forget());
        }

        return $response;
    }
}
