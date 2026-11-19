<?php

declare(strict_types=1);

namespace Modules\Store\Services;

use LogicException;

/** Exact decimal arithmetic for store quantities (bcmath, scale 3). Non-numeric input is a programming error. */
final class Decimal
{
    public const int SCALE = 3;

    public static function add(string $a, string $b): string
    {
        return bcadd(self::numeric($a), self::numeric($b), self::SCALE);
    }

    public static function sub(string $a, string $b): string
    {
        return bcsub(self::numeric($a), self::numeric($b), self::SCALE);
    }

    /** -1, 0 or 1 */
    public static function cmp(string $a, string $b): int
    {
        return bccomp(self::numeric($a), self::numeric($b), self::SCALE);
    }

    /** "2.500" → "2.5", "3.000" → "3" */
    public static function display(string $a): string
    {
        $value = self::add($a, '0');

        return str_contains($value, '.') ? rtrim(rtrim($value, '0'), '.') : $value;
    }

    /** @return numeric-string */
    private static function numeric(string $value): string
    {
        if (! is_numeric($value)) {
            throw new LogicException("Not a decimal quantity: '{$value}'.");
        }

        return $value;
    }
}
