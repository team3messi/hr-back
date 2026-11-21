<?php

declare(strict_types=1);

namespace Modules\Attendance\Services\DevicePush;

/**
 * Device IP allow-lists (T8, owner decision): single IPv4 / IPv6 addresses or CIDR ranges no wider than an IPv4
 * /24 or an IPv6 /48 (an IPv4-mapped IPv6 range "::ffff:a.b.c.d/n" counts as IPv4 /(n-96)).
 */
final class IpAllowList
{
    private const string MAPPED_PREFIX = '::ffff:';

    /**
     * Security audit G-04 / H-16: each device is allow-listed by its OWN single public address, never a range (any other
     * host behind the same NAT range could forge punches). Accepted: an IPv4 or IPv6 address, optionally written as
     * /32 or /128. Null when valid, otherwise 'invalid' (not an IP) or 'range' (a CIDR range).
     */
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

        $single = filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false ? 32 : 128;

        if ((int) $bits > $single) {
            return 'invalid';
        }

        return (int) $bits === $single ? null : 'range';
    }

    /**
     * Whether $ip is EXACTLY one of the single addresses in $entries. Entries that are ranges (stored before the /32
     * rule) never match. IPv4-mapped IPv6 addresses (::ffff:a.b.c.d) are compared as their IPv4 address.
     *
     * @param  list<string>  $entries
     */
    public static function allows(string $ip, array $entries): bool
    {
        $client = self::normalize($ip);

        if ($client === null) {
            return false;
        }

        foreach ($entries as $entry) {
            if (self::problem($entry) !== null) {
                continue; // a range or garbage: never trusted
            }

            if (self::normalize(explode('/', trim($entry), 2)[0]) === $client) {
                return true;
            }
        }

        return false;
    }

    /** The canonical text of an address (IPv6 compressed, mapped IPv4 unwrapped), or null when not an IP. */
    private static function normalize(string $address): ?string
    {
        $packed = @inet_pton(trim($address));

        if ($packed === false) {
            return null;
        }

        $text = inet_ntop($packed);

        if ($text === false) {
            return null;
        }

        $text = strtolower($text);

        if (str_starts_with($text, self::MAPPED_PREFIX)) {
            $ipv4 = substr($text, strlen(self::MAPPED_PREFIX));

            if (filter_var($ipv4, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
                return $ipv4;
            }
        }

        return $text;
    }
}
