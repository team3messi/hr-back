<?php

declare(strict_types=1);

namespace Modules\Store\Services\Import;

use Carbon\CarbonImmutable;
use Modules\Store\Enums\StoreItemKind;
use Modules\Store\Enums\StoreUnit;
use Throwable;

/**
 * How workbook text is compared and read (D7, D9, the export's formats):
 * - key(): spaces trimmed and collapsed, one leading "'" dropped before = + - @ TAB CR (the export's formula escape),
 *   Latin letters lower-cased, Arabic diacritics and tatweel removed: EXACT matching;
 * - folded(): key() plus أ/إ/آ/ٱ → ا, ة → ه, ى → ي: only ever a SUGGESTION;
 * - values: quantities as decimal strings, dates as Excel serials / dates / Y-m-d, the Arabic and English labels of
 *   units, kinds and yes / no.
 */
final class ImportText
{
    /** Text that a spreadsheet would run as a formula (never stored at the start of a new value). */
    private const string FORMULA_START = '/^[=+\-@\t\r]/u';

    private const array ARABIC_DIGITS = ['٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9', '٫' => '.'];

    /** The cell as trimmed text with collapsed spaces and the export's formula escape undone; '' when empty. */
    public static function clean(mixed $value): string
    {
        if ($value === null || is_array($value)) {
            return '';
        }

        if (is_bool($value)) {
            return $value ? '1' : '0';
        }

        $text = is_float($value) ? self::number($value) : (string) $value;
        $text = trim((string) preg_replace('/[\s\x{00A0}\x{200B}-\x{200F}]+/u', ' ', $text));

        // The export writes "'=x" for a text starting with = + - @ TAB CR: undo exactly one such escape.
        if (preg_match('/^\'[=+\-@\t\r]/u', $text) === 1) {
            $text = mb_substr($text, 1);
        }

        return $text;
    }

    /** The exact-match key of a name. */
    public static function key(mixed $value): string
    {
        $text = (string) preg_replace('/[\x{064B}-\x{065F}\x{0670}\x{0640}]/u', '', self::clean($value));

        return mb_strtolower($text);
    }

    /** The letter-folded key (suggestions only). */
    public static function folded(mixed $value): string
    {
        return strtr(self::key($value), ['أ' => 'ا', 'إ' => 'ا', 'آ' => 'ا', 'ٱ' => 'ا', 'ة' => 'ه', 'ى' => 'ي']);
    }

    /** True when the text would start a formula in a spreadsheet. */
    public static function isUnsafe(string $text): bool
    {
        return preg_match(self::FORMULA_START, $text) === 1;
    }

    /**
     * A non-negative decimal string with up to 3 decimals ("2.500"), null when empty, false when not a number.
     */
    public static function decimal(mixed $value): string|false|null
    {
        if (is_int($value)) {
            return $value < 0 ? false : $value.'.000';
        }

        if (is_float($value)) {
            $value = self::number($value);
        }

        $text = strtr(self::clean($value), self::ARABIC_DIGITS);

        if ($text === '') {
            return null;
        }

        if (preg_match('/^(\d{1,9})(?:\.(\d{1,3}))?$/', $text, $m) !== 1) {
            return false;
        }

        return ltrim($m[1], '0') === '' ? '0.'.str_pad($m[2] ?? '', 3, '0') : ltrim($m[1], '0').'.'.str_pad($m[2] ?? '', 3, '0');
    }

    /** True when a decimal string is a whole number. */
    public static function isWhole(string $decimal): bool
    {
        return str_ends_with($decimal, '.000');
    }

    /** A date from an Excel serial, a date cell (stored as Y-m-d) or "Y-m-d" (also d/m/Y); null when empty, false when invalid. */
    public static function date(mixed $value): CarbonImmutable|false|null
    {
        if (is_int($value) || is_float($value)) {
            $days = (int) floor((float) $value);

            return $days < 1 || $days > 2958465 ? false : CarbonImmutable::create(1899, 12, 30)?->addDays($days)->startOfDay() ?? false;
        }

        $text = strtr(self::clean($value), self::ARABIC_DIGITS);

        if ($text === '') {
            return null;
        }

        foreach (['!Y-m-d', '!Y/m/d', '!d/m/Y', '!d-m-Y'] as $format) {
            try {
                $date = CarbonImmutable::createFromFormat($format, $text);
            } catch (Throwable) {
                continue;
            }

            if ($date instanceof CarbonImmutable && $date->format(ltrim($format, '!')) === $text) {
                return $date->startOfDay();
            }
        }

        return false;
    }

    /** yes / no in Arabic or English (also 1 / 0, true / false); null when empty, 'invalid' otherwise. */
    public static function yesNo(mixed $value): bool|string|null
    {
        if (is_bool($value)) {
            return $value;
        }

        return match (self::key($value)) {
            '' => null,
            'نعم', 'yes', 'y', '1', 'true', 'صح' => true,
            'لا', 'no', 'n', '0', 'false', 'خطا' => false,
            default => 'invalid',
        };
    }

    /** The unit by its Arabic or English label or its value; null when empty, false when unknown. */
    public static function unit(mixed $value): StoreUnit|false|null
    {
        $key = self::key($value);

        if ($key === '') {
            return null;
        }

        foreach (StoreUnit::cases() as $unit) {
            $labels = [$unit->value, self::key(trans('store.units.'.$unit->value, [], 'ar')), self::key(trans('store.units.'.$unit->value, [], 'en'))];

            if (in_array($key, $labels, true)) {
                return $unit;
            }
        }

        return false;
    }

    /** The kind: "مستردة" / "مستهلكة" (also returnable / consumable and the app's words); null when empty, false when unknown. */
    public static function kind(mixed $value): StoreItemKind|false|null
    {
        return match (self::key($value)) {
            '' => null,
            // The app's own words too ("قابلة للإرجاع" / "استهلاكية"), so a value copied from a screen is accepted.
            'مستردة', 'مسترده', 'مسترجعة', 'returnable', 'عهدة', 'قابلة للإرجاع', 'قابله للارجاع' => StoreItemKind::Returnable,
            'مستهلكة', 'مستهلكه', 'consumable', 'استهلاكية', 'استهلاكيه' => StoreItemKind::Consumable,
            default => false,
        };
    }

    private static function number(float $value): string
    {
        return rtrim(rtrim(number_format($value, 3, '.', ''), '0'), '.');
    }
}
