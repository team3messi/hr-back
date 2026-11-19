<?php

declare(strict_types=1);

namespace Modules\Shared\Support;

/**
 * Normalization of fingerprint IDs (owner decision 2026-11-20). Use it EVERYWHERE an ID is stored or compared:
 * device pushes, file imports, linking, and employee records. The SQL mirror (UnmatchedPunchAssigner) must apply
 * EXACTLY the same steps:
 *
 * 1. Trim, at both ends, the characters in TRIM_CLASS (an explicit list, so PHP and SQL agree): ASCII whitespace
 *    U+0009–000D and U+0020, NBSP U+00A0, U+1680, U+2000–200A, zero-width and direction marks U+200B–200F,
 *    U+2028, U+2029, U+202F, U+205F, U+3000, the Arabic letter mark U+061C, and the BOM U+FEFF.
 * 2. Convert Arabic-Indic digits U+0660–0669 and Persian digits U+06F0–06F9 to ASCII 0–9.
 * 3. If the result is only ASCII digits: strip leading zeros ('0077' → '77'; all zeros → '0').
 *    Otherwise keep it as is (case-sensitive; 'A07' ≠ 'A7').
 */
final class FingerprintId
{
    public const string TRIM_CLASS = '\x{0009}-\x{000D}\x{0020}\x{00A0}\x{1680}\x{2000}-\x{200F}\x{2028}\x{2029}\x{202F}\x{205F}\x{3000}\x{061C}\x{FEFF}';

    private const array DIGITS = [
        '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
        '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4', '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
    ];

    public static function normalize(string $id): string
    {
        $trimmed = preg_replace('/^['.self::TRIM_CLASS.']+|['.self::TRIM_CLASS.']+$/u', '', $id);
        $id = strtr(is_string($trimmed) ? $trimmed : trim($id), self::DIGITS);

        if ($id !== '' && ctype_digit($id)) {
            $stripped = ltrim($id, '0');

            return $stripped === '' ? '0' : $stripped;
        }

        return $id;
    }

    public static function normalizeNullable(?string $id): ?string
    {
        if ($id === null) {
            return null;
        }

        $normalized = self::normalize($id);

        return $normalized === '' ? null : $normalized;
    }
}
