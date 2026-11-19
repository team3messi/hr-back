<?php

declare(strict_types=1);

namespace Modules\Shared\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Picks the API language from the Accept-Language header (ar / en). Default: Arabic.
 *
 * The locale is set on EVERY request, so a long-running process (queue worker, Octane, tests)
 * never carries the previous request's language over to a request without the header.
 */
final class SetLocaleFromHeader
{
    public function handle(Request $request, Closure $next): Response
    {
        /** @var list<string> $supported */
        $supported = config('hr.supported_locales');
        $default = config()->string('hr.default_locale');

        $header = $request->headers->get('Accept-Language');
        $preferred = is_string($header) && trim($header) !== '' ? $request->getPreferredLanguage($supported) : null;

        app()->setLocale(is_string($preferred) && in_array($preferred, $supported, true) ? $preferred : $default);

        return $next($request);
    }
}
