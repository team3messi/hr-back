<?php

declare(strict_types=1);

namespace Modules\Attendance\Services\DevicePush;

use Carbon\CarbonImmutable;
use Throwable;

/**
 * ZKTeco ADMS ("push SDK" / iclock) protocol: the texts the device expects and the parsing of ATTLOG uploads.
 *
 * - Handshake: GET /iclock/cdata?SN=…&options=all → "GET OPTION FROM: <SN>" + key=value options. We only ask for
 *   attendance logs (TransFlag=TransData AttLog), in real time (Realtime=1), resending everything not yet
 *   acknowledged (ATTLOGStamp=None); operation logs and photos are suppressed (Stamp 9999).
 * - Upload: POST /iclock/cdata?SN=…&table=ATTLOG, one record per line:
 *   PIN \t YYYY-MM-DD HH:MM:SS \t status \t verify \t workcode \t reserved… → reply "OK: <n>".
 * - The device clock is local time (T9: Asia/Baghdad); TimeZone=3 tells the device it is UTC+3.
 */
final class AdmsProtocol
{
    public const string TIMEZONE = 'Asia/Baghdad';

    /** Lines handled per push; the device resends what it didn't get acknowledged. */
    public const int MAX_LINES_PER_PUSH = 5000;

    /** Device clock drift accepted for "future" punches. */
    public const int FUTURE_TOLERANCE_MINUTES = 5;

    /** Older punches are implausible (wrong device clock, corrupted memory). */
    public const int MAX_AGE_YEARS = 2;

    /** Lines of the handshake reply (without the first "GET OPTION FROM" line). */
    public const array OPTIONS = [
        'ATTLOGStamp' => 'None',
        'OPERLOGStamp' => '9999',
        'ATTPHOTOStamp' => '9999',
        'ErrorDelay' => '30',
        'Delay' => '10',
        'TransTimes' => '00:00;14:05',
        'TransInterval' => '1',
        'TransFlag' => 'TransData AttLog',
        'TimeZone' => '3',
        'Realtime' => '1',
        'Encrypt' => 'None',
    ];

    public function handshake(string $serialNumber): string
    {
        $lines = ['GET OPTION FROM: '.$serialNumber];

        foreach (self::OPTIONS as $key => $value) {
            $lines[] = "{$key}={$value}";
        }

        return implode("\r\n", $lines)."\r\n";
    }

    /**
     * Parses an ATTLOG body, at most $maxLines non-blank lines (the rest is left for the device to resend).
     * A line is invalid (never stored, never fatal for the batch) when it isn't valid UTF-8, contains control
     * characters other than TAB, has no PIN, or its time is malformed or implausible (more than
     * FUTURE_TOLERANCE_MINUTES ahead, or older than MAX_AGE_YEARS).
     *
     * @return array{punches: list<array{fingerprint_id: string, punched_at: CarbonImmutable, raw: array<string, string|null>}>, invalid: list<string>, truncated: int}
     */
    public function parseAttendanceLog(string $body, int $maxLines = self::MAX_LINES_PER_PUSH): array
    {
        $punches = [];
        $invalid = [];
        $read = 0;
        $truncated = 0;
        $latest = CarbonImmutable::now(self::TIMEZONE)->addMinutes(self::FUTURE_TOLERANCE_MINUTES);
        $earliest = CarbonImmutable::now(self::TIMEZONE)->subYears(self::MAX_AGE_YEARS);

        foreach (preg_split('/\r\n|\r|\n/', $body) ?: [] as $line) {
            if (trim($line) === '') {
                continue;
            }

            if ($read >= $maxLines) {
                $truncated++;

                continue;
            }

            $read++;

            if (! mb_check_encoding($line, 'UTF-8') || preg_match('/[\x00-\x08\x0B-\x1F\x7F]/', $line) === 1) {
                $invalid[] = $line;

                continue;
            }

            $fields = array_map(trim(...), explode("\t", $line));
            $pin = $fields[0];
            $time = $this->parseTime($fields[1] ?? '');

            if ($pin === '' || mb_strlen($pin) > 32 || $time === null || $time->greaterThan($latest) || $time->lessThan($earliest)) {
                $invalid[] = $line;

                continue;
            }

            $punches[] = [
                'fingerprint_id' => $pin,
                'punched_at' => $time,
                'raw' => [
                    'line' => $line,
                    'status' => $fields[2] ?? null,
                    'verify' => $fields[3] ?? null,
                    'work_code' => $fields[4] ?? null,
                ],
            ];
        }

        return ['punches' => $punches, 'invalid' => $invalid, 'truncated' => $truncated];
    }

    private function parseTime(string $value): ?CarbonImmutable
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $value) !== 1) {
            return null;
        }

        try {
            $time = CarbonImmutable::createFromFormat('Y-m-d H:i:s', $value, self::TIMEZONE);
        } catch (Throwable) {
            return null;
        }

        // Rejects overflowing dates such as 2026-02-31 that createFromFormat would roll over.
        return $time instanceof CarbonImmutable && $time->format('Y-m-d H:i:s') === $value ? $time : null;
    }
}
