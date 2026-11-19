<?php

declare(strict_types=1);

namespace Modules\Shared\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Picks the API language from the Accept-Language header (ar / en). Default: Arabic.
 */
final class SetLocaleFromHeader
{
    public function handle(Request $request, Closure $next): Response
    {
        /** @var list<string> $supported */
        $supported = config('hr.supported_locales');

        $preferred = $request->getPreferredLanguage($supported);

        if (is_string($preferred) && $request->hasHeader('Accept-Language')) {
            app()->setLocale($preferred);
        }

        return $next($request);
    }
}
