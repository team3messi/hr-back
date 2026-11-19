<?php

declare(strict_types=1);

namespace Modules\Attendance\Services\Import;

use Carbon\CarbonImmutable;
use Carbon\Exceptions\InvalidFormatException;
use Generator;

/**
 * Reads ZKTeco attlog and simple CSV attendance files (T8), streaming: lines come in one by one (from fgets) and
 * rows go out one by one.
 *
 * - The file must be UTF-8 (a UTF-8 BOM is skipped); a UTF-16 BOM is refused ("save as UTF-8").
 * - Times are wall-clock times of the device, read as Asia/Baghdad (T9): `Y-m-d H:i:s` or `Y-m-d H:i`.
 *   Punches more than 5 minutes in the future ('future') or older than 2 years ('too_old') are invalid.
 * - Only the fingerprint ID and time fields must be clean UTF-8 without control characters; other columns are
 *   ignored (an ignored column in another encoding doesn't invalidate the line). The raw line kept with the punch
 *   is scrubbed so it can always be stored.
 * - Blank lines are skipped; every other data line is either a punch or an invalid line (never fatal).
 * - Only a file that can't be read at all (empty, UTF-16, unknown format, CSV without the header) throws
 *   ImportFileException, before any row is produced.
 */
final class AttendanceFileParser
{
    public const string TIMEZONE = 'Asia/Baghdad';

    /** Same limit as employees.fingerprint_id. */
    public const int MAX_FINGERPRINT_LENGTH = 32;

    /** Punches later than now + this are rejected as 'future' (device clock drift tolerance). */
    public const int FUTURE_TOLERANCE_MINUTES = 5;

    /** Punches older than now - this are rejected as 'too_old' (same rule as the device push). */
    public const int MAX_AGE_YEARS = 2;

    /** Longest raw line text kept with a punch. */
    private const int MAX_RAW_LENGTH = 500;

    private const array TIME_FORMATS = ['Y-m-d H:i:s', 'Y-m-d H:i'];

    private const array CSV_COLUMNS = ['fingerprint_id', 'punched_at'];

    /** Control characters PostgreSQL text/jsonb can't hold (NUL) or that never belong in a field. Tab is allowed. */
    private const string CONTROL_CHARACTERS = '/[\x00-\x08\x0A-\x1F\x7F]/';

    /**
     * @param  iterable<int, string>  $lines  the file's lines in order, keyed by 1-based line number (line endings allowed)
     *
     * @throws ImportFileException
     */
    public function parse(iterable $lines, ?ImportFormat $format = null): ParsedFile
    {
        $source = $this->nonBlankLines($lines);

        if (! $source->valid()) {
            throw new ImportFileException('empty_file');
        }

        $first = $source->current();

        if (str_starts_with($first, "\xFF\xFE") || str_starts_with($first, "\xFE\xFF")) {
            throw new ImportFileException('utf16');
        }

        $format ??= $this->detect($first);

        if ($format === ImportFormat::Attlog) {
            return new ParsedFile($format, $this->rows($source, $this->attlogRow(...)));
        }

        $positions = $this->csvHeader($first);

        if ($positions === null) {
            throw new ImportFileException('csv_header_missing');
        }

        $source->next(); // skip the header

        return new ParsedFile($format, $this->rows($source, fn (int $number, string $line): ParsedPunch|InvalidLine => $this->csvRow($number, $line, $positions)));
    }

    /**
     * Non-blank lines without line endings, keyed by line number; the UTF-8 BOM of line 1 removed.
     *
     * @param  iterable<int, string>  $lines
     * @return Generator<int, string>
     */
    private function nonBlankLines(iterable $lines): Generator
    {
        foreach ($lines as $number => $line) {
            if ($number === 1 && str_starts_with($line, "\u{FEFF}")) {
                $line = substr($line, 3);
            }

            $line = rtrim($line, "\r\n");

            if (trim($line) !== '') {
                yield $number => $line;
            }
        }
    }

    /**
     * @param  Generator<int, string>  $source  positioned on the first data line
     * @param  callable(int, string): (ParsedPunch|InvalidLine)  $row
     * @return Generator<int, ParsedPunch|InvalidLine>
     */
    private function rows(Generator $source, callable $row): Generator
    {
        while ($source->valid()) {
            yield $row($source->key(), $source->current());
            $source->next();
        }
    }

    /** @throws ImportFileException */
    private function detect(string $first): ImportFormat
    {
        if ($this->csvHeader($first) !== null) {
            return ImportFormat::Csv;
        }

        if (str_contains($first, "\t")) {
            return ImportFormat::Attlog;
        }

        throw new ImportFileException('unknown_format');
    }

    private function attlogRow(int $number, string $line): ParsedPunch|InvalidLine
    {
        $columns = explode("\t", $line, 3);

        if (count($columns) < 2) {
            return new InvalidLine($number, 'columns');
        }

        return $this->punch($number, $line, $columns[0], $columns[1]);
    }

    /** @param  array{fingerprint_id: int, punched_at: int}  $positions */
    private function csvRow(int $number, string $line, array $positions): ParsedPunch|InvalidLine
    {
        $columns = str_getcsv($line, ',', '"', '');
        $fingerprint = $columns[$positions['fingerprint_id']] ?? null;
        $time = $columns[$positions['punched_at']] ?? null;

        if ($fingerprint === null || $time === null) {
            return new InvalidLine($number, 'columns');
        }

        return $this->punch($number, $line, $fingerprint, $time);
    }

    /**
     * Column positions of the CSV header, or null when the line isn't one (extra columns are allowed and ignored).
     *
     * @return array{fingerprint_id: int, punched_at: int}|null
     */
    private function csvHeader(string $line): ?array
    {
        $names = array_map(fn (?string $name): string => strtolower(trim((string) $name)), str_getcsv($line, ',', '"', ''));
        $fingerprint = array_search(self::CSV_COLUMNS[0], $names, true);
        $time = array_search(self::CSV_COLUMNS[1], $names, true);

        if (! is_int($fingerprint) || ! is_int($time)) {
            return null;
        }

        return ['fingerprint_id' => $fingerprint, 'punched_at' => $time];
    }

    private function punch(int $number, string $line, string $fingerprint, string $time): ParsedPunch|InvalidLine
    {
        if (! $this->isCleanText($fingerprint) || ! $this->isCleanText($time)) {
            return new InvalidLine($number, 'encoding');
        }

        $fingerprint = trim($fingerprint);

        if ($fingerprint === '' || mb_strlen($fingerprint) > self::MAX_FINGERPRINT_LENGTH || preg_match('/\s/u', $fingerprint) === 1) {
            return new InvalidLine($number, 'fingerprint_id');
        }

        $punchedAt = $this->time(trim($time));

        if ($punchedAt === null) {
            return new InvalidLine($number, 'punched_at');
        }

        if ($punchedAt->greaterThan(now()->addMinutes(self::FUTURE_TOLERANCE_MINUTES))) {
            return new InvalidLine($number, 'future');
        }

        if ($punchedAt->lessThan(now()->subYears(self::MAX_AGE_YEARS))) {
            return new InvalidLine($number, 'too_old');
        }

        return new ParsedPunch($number, $fingerprint, $punchedAt, $this->rawText($line));
    }

    private function isCleanText(string $value): bool
    {
        return mb_check_encoding($value, 'UTF-8') && preg_match(self::CONTROL_CHARACTERS, $value) === 0;
    }

    /** The line as storable text: invalid UTF-8 replaced, control characters (but tab) removed, length capped. */
    private function rawText(string $line): string
    {
        $text = preg_replace(self::CONTROL_CHARACTERS, '', mb_scrub($line, 'UTF-8')) ?? '';

        return mb_substr($text, 0, self::MAX_RAW_LENGTH);
    }

    /** `Y-m-d H:i:s` or `Y-m-d H:i` (seconds = 0), Asia/Baghdad; null when it's neither or an impossible date. */
    private function time(string $time): ?CarbonImmutable
    {
        foreach (self::TIME_FORMATS as $format) {
            try {
                $parsed = CarbonImmutable::createFromFormat('!'.$format, $time, self::TIMEZONE);
            } catch (InvalidFormatException) {
                continue;
            }

            // createFromFormat rolls over impossible dates (02-30 → 03-02); the round trip rejects them.
            if ($parsed instanceof CarbonImmutable && $parsed->format($format) === $time) {
                return $parsed;
            }
        }

        return null;
    }
}
