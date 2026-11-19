<?php

declare(strict_types=1);

namespace Modules\Shared\Support;

/**
 * Owner decision 2026-11-20: numeric fingerprint IDs match regardless of leading zeros ('0001' = '1').
 * IDs containing anything but digits are kept exactly as typed (only trimmed). Use this EVERYWHERE an ID is stored
 * or compared: device pushes, file imports, linking, and employee records.
 */
final class FingerprintId
{
    public static function normalize(string $id): string
    {
        $id = trim($id);

        if ($id !== '' && ctype_digit($id)) {
            $stripped = ltrim($id, '0');

            return $stripped === '' ? '0' : $stripped;
        }

        return $id;
    }

    public static function normalizeNullable(?string $id): ?string
    {
        return $id === null || trim($id) === '' ? null : self::normalize($id);
    }
}
