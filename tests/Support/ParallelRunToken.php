<?php

declare(strict_types=1);

namespace Tests\Support;

/**
 * The parallel-testing token, unique per RUN and per process.
 *
 * Under `php artisan test --parallel`, ParaTest sets TEST_TOKEN to the process number (1..N), the same numbers in every
 * concurrent run. Laravel builds both the per-process database (`<db>_test_<token>`) and the Storage::fake root
 * (`…/disks/<disk>_test_<token>`) from that token, so two runs at once (different workers, different DB_DATABASE)
 * shared their fake disks and wiped each other's files. Here the token also carries the run's own database
 * (DB_DATABASE hr_test_w4 → "w4"): `w4_3` → database hr_test_w4_test_w4_3, fake disk local_test_w4_3.
 * Outside --parallel nothing changes (TEST_TOKEN as given, e.g. w4).
 */
final class ParallelRunToken
{
    /** The token for this process, or null when not running under --parallel. */
    public static function resolve(): ?string
    {
        $process = $_SERVER['TEST_TOKEN'] ?? null;

        if (empty($_SERVER['LARAVEL_PARALLEL_TESTING']) || ! is_scalar($process) || (string) $process === '') {
            return null;
        }

        return self::run().'_'.$process;
    }

    /** The run's name from its database: hr_test_w4 → w4 (letters, digits and _ only). */
    public static function run(): string
    {
        $database = getenv('DB_DATABASE');
        $database = is_string($database) && $database !== '' ? $database : (string) ($_SERVER['DB_DATABASE'] ?? 'run');
        $name = (string) preg_replace('/[^a-z0-9_]/', '', strtolower((string) preg_replace('/^hr_test_?/', '', $database)));

        return $name !== '' ? $name : 'run';
    }
}
