<?php

declare(strict_types=1);

namespace Modules\Exports\Services;

use Carbon\CarbonImmutable;
use DateTimeImmutable;
use Throwable;

/**
 * The typed value of one exported cell (§6b "Cells"): numbers and dates stay typed; every other value is text, and text
 * that a spreadsheet would read as a formula (starting with =, +, -, @, tab or carriage return) gets a leading "'".
 */
final readonly class CellValue
{
    private const string DATE = '/^\d{4}-\d{2}-\d{2}$/';

    private const string DATETIME = '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(:\d{2}(\.\d+)?)?(Z|[+-]\d{2}:?\d{2})?$/';

    /** A decimal sent as a string (e.g. "1.50", "1500000.00"); plain digit strings (ids, numbers) stay text. */
    private const string DECIMAL = '/^-?(0|[1-9]\d{0,14})\.\d{1,6}$/';

    private const array FORMULA_STARTS = ['=', '+', '-', '@', "\t", "\r"];

    private function __construct(
        public string $kind,
        public string|int|float|bool|DateTimeImmutable|null $value,
    ) {}

    public static function of(mixed $raw): self
    {
        return match (true) {
            $raw === null => new self('empty', null),
            is_bool($raw) => new self('bool', $raw),
            is_int($raw), is_float($raw) => new self('number', $raw),
            is_string($raw) => self::fromString($raw),
            default => new self('empty', null),
        };
    }

    public static function text(string $value): self
    {
        return new self('text', self::guard($value));
    }

    /** The value as display text (PDF). */
    public function display(): string
    {
        return match (true) {
            $this->value instanceof DateTimeImmutable => $this->kind === 'date'
                ? $this->value->format('Y-m-d')
                : $this->value->format('Y-m-d H:i'),
            is_bool($this->value) => $this->value ? '✓' : '✗',
            $this->value === null => '',
            default => (string) $this->value,
        };
    }

    public static function guard(string $value): string
    {
        return $value !== '' && in_array($value[0], self::FORMULA_STARTS, true) ? "'".$value : $value;
    }

    private static function fromString(string $raw): self
    {
        if ($raw === '') {
            return new self('empty', null);
        }

        if (preg_match(self::DECIMAL, $raw) === 1) {
            return new self('number', (float) $raw);
        }

        try {
            $date = preg_match(self::DATE, $raw) === 1
                ? CarbonImmutable::createFromFormat('!Y-m-d', $raw, config()->string('app.timezone'))
                : null;

            if ($date instanceof CarbonImmutable && $date->format('Y-m-d') === $raw) {
                return new self('date', $date->toDateTimeImmutable());
            }

            if (preg_match(self::DATETIME, $raw) === 1) {
                return new self('datetime', CarbonImmutable::parse($raw)->setTimezone(config()->string('app.timezone'))->toDateTimeImmutable());
            }
        } catch (Throwable) {
            // not a real date (e.g. 2026-13-40): keep the text
        }

        return new self('text', self::guard($raw));
    }
}
