<?php

declare(strict_types=1);

namespace Modules\Shared\Http\Middleware;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * V28: every JSON answer of the API (resources, errors, 401 / 403 / 422) carries Arabic and other non-ASCII text as
 * UTF-8 instead of \\u escapes. The response's other encoding flags are kept.
 */
final class JsonUnescapedUnicode
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if ($response instanceof JsonResponse) {
            $response->setEncodingOptions($response->getEncodingOptions() | JSON_UNESCAPED_UNICODE);
        }

        return $response;
    }
}
