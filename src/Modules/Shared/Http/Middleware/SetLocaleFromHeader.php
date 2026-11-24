<?php

declare(strict_types=1);

namespace Modules\Shared\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Picks the API language from the Accept-Language header (ar / en). V28: without a supported header the API answers
 * in English (`hr.api_default_locale`), whatever the user's saved language; validation, auth (401 / 403) and business
 * errors follow it. Emails and notifications use the recipient's users.locale instead (HasLocalePreference).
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
        $default = config()->string('hr.api_default_locale');

        app()->setLocale($this->requested($request, $supported) ?? $default);

        return $next($request);
    }

    /**
     * The first language of the header (in its q order) that is supported, by primary subtag ("ar-IQ" → ar); null when
     * none is (Symfony's getPreferredLanguage() would return the first SUPPORTED one instead, i.e. never the default).
     *
     * @param  list<string>  $supported
     */
    private function requested(Request $request, array $supported): ?string
    {
        $header = $request->headers->get('Accept-Language');

        if (! is_string($header) || trim($header) === '') {
            return null;
        }

        foreach ($request->getLanguages() as $language) {
            $primary = strtolower(explode('_', str_replace('-', '_', $language))[0]);

            if (in_array($primary, $supported, true)) {
                return $primary;
            }
        }

        return null;
    }
}
