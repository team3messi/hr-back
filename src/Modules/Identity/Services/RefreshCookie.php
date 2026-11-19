<?php

declare(strict_types=1);

namespace Modules\Identity\Services;

use Illuminate\Http\Request;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Cookie;

/**
 * The refresh-token cookie (config `hr.auth.refresh_cookie`): HttpOnly, Secure, SameSite=Strict,
 * Path=/api/v1/auth, Max-Age = the refresh inactivity window. Not encrypted (the api middleware group
 * has no EncryptCookies): the value is a random 80-character token whose sha256 alone is stored.
 */
final class RefreshCookie
{
    public function make(string $token): Cookie
    {
        return $this->build($token, now()->addDays(config()->integer('hr.auth.refresh_inactivity_days'))->getTimestamp());
    }

    /** An already-expired cookie with the same attributes, so the browser deletes it. */
    public function forget(): Cookie
    {
        return $this->build('', now()->subYears(5)->getTimestamp());
    }

    public function read(Request $request): ?string
    {
        $value = $request->cookie($this->name());

        return is_string($value) && $value !== '' ? $value : null;
    }

    public function name(): string
    {
        return config()->string('hr.auth.refresh_cookie.name');
    }

    private function build(string $value, int $expiresAt): Cookie
    {
        $domain = config('hr.auth.refresh_cookie.domain');

        return Cookie::create(
            $this->name(),
            $value,
            $expiresAt,
            config()->string('hr.auth.refresh_cookie.path'),
            is_string($domain) && $domain !== '' ? $domain : null,
            config()->boolean('hr.auth.refresh_cookie.secure'),
            true,
            false,
            $this->sameSite(),
        );
    }

    /**
     * Only 'strict' or 'lax': 'none' would send the refresh cookie on cross-site requests.
     *
     * @return Cookie::SAMESITE_STRICT|Cookie::SAMESITE_LAX
     */
    private function sameSite(): string
    {
        $sameSite = config()->string('hr.auth.refresh_cookie.same_site');

        return match (strtolower($sameSite)) {
            'strict' => Cookie::SAMESITE_STRICT,
            'lax' => Cookie::SAMESITE_LAX,
            default => throw new InvalidArgumentException(
                "hr.auth.refresh_cookie.same_site must be 'strict' or 'lax', '{$sameSite}' given.",
            ),
        };
    }
}
