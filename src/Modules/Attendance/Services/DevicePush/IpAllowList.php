<?php

declare(strict_types=1);

namespace Modules\Attendance\Services\DevicePush;

use Symfony\Component\HttpFoundation\IpUtils;

/**
 * Device IP allow-lists (T8, owner decision): single IPv4 / IPv6 addresses or CIDR ranges no wider than an IPv4
 * /24 or an IPv6 /48 (an IPv4-mapped IPv6 range "::ffff:a.b.c.d/n" counts as IPv4 /(n-96)).
 */
final class IpAllowList
{
    public const int MIN_IPV4_PREFIX = 24;

    public const int MIN_IPV6_PREFIX = 48;

    private const string MAPPED_PREFIX = '::ffff:';

    /** Null when valid, otherwise 'invalid' (not an IP / CIDR) or 'too_broad'. */
    public static function problem(string $entry): ?string
    {
        $parts = explode('/', trim($entry), 2);
        $address = $parts[0];
        $bits = $parts[1] ?? null;

        if (filter_var($address, FILTER_VALIDATE_IP) === false) {
            return 'invalid';
        }

        if ($bits === null) {
            return null;
        }

        if (! ctype_digit($bits)) {
            return 'invalid';
        }

        $prefix = (int) $bits;
        $mapped = self::mappedIpv4($address);

        if (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            return $prefix > 32 ? 'invalid' : ($prefix < self::MIN_IPV4_PREFIX ? 'too_broad' : null);
        }

        if ($prefix > 128) {
            return 'invalid';
        }

        $minimum = $mapped !== null ? 96 + self::MIN_IPV4_PREFIX : self::MIN_IPV6_PREFIX;

        return $prefix < $minimum ? 'too_broad' : null;
    }

    /**
     * Whether $ip is allowed. IPv4-mapped IPv6 entries also match the plain IPv4 client address (and vice versa,
     * which Symfony's IpUtils already does for a mapped client).
     *
     * @param  list<string>  $entries
     */
    public static function allows(string $ip, array $entries): bool
    {
        $expanded = $entries;

        foreach ($entries as $entry) {
            $parts = explode('/', $entry, 2);
            $address = $parts[0];
            $bits = $parts[1] ?? null;
            $ipv4 = self::mappedIpv4($address);

            if ($ipv4 !== null) {
                $expanded[] = $bits === null ? $ipv4 : $ipv4.'/'.max(0, (int) $bits - 96);
            }
        }

        return IpUtils::checkIp($ip, $expanded);
    }

    private static function mappedIpv4(string $address): ?string
    {
        if (! str_starts_with(strtolower($address), self::MAPPED_PREFIX)) {
            return null;
        }

        $ipv4 = substr($address, strlen(self::MAPPED_PREFIX));

        return filter_var($ipv4, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false ? $ipv4 : null;
    }
}
