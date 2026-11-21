<?php

declare(strict_types=1);

namespace Modules\Shared\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Owner decision (2026-11-21): the fingerprint device connection is decided before go-live. Until then the ZKTeco push
 * endpoints (/iclock/*) are OFF by default and answer 404 (HR_DEVICE_PUSH_ENABLED=true turns them on). Read on every
 * request, so the flag can be flipped without a redeploy (after config:cache, via a config refresh).
 */
final class EnsureDevicePushEnabled
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless(config()->boolean('hr.attendance.device_push_enabled'), 404);

        return $next($request);
    }
}
