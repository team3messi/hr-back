<?php

declare(strict_types=1);

namespace Modules\Attendance\Services;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Attendance\Enums\PunchSource;
use Modules\Attendance\Events\PunchesRecorded;
use Modules\Attendance\Models\AttendanceDevice;
use Modules\Attendance\Services\DevicePush\PunchQuarantine;
use Modules\Employees\Models\Employee;
use Modules\Identity\Models\User;
use Modules\Shared\Support\FingerprintId;

/**
 * The ONE way to store punches (device, import, manual, correction), so duplicate handling, employee matching and
 * recalculation behave the same everywhere.
 *
 * - Device/import punches are matched to an employee by (normalized) fingerprint ID; unknown IDs are stored unmatched
 *   (employee_id null, T8). Exact duplicates (same fingerprint ID + time) are silently ignored (T8).
 * - Each call is one short transaction holding a FingerprintLock on its IDs, with one multi-row INSERT per
 *   CHUNK_SIZE punches. Callers with large inputs (file imports) call it once per chunk.
 * - After commit, PunchesRecorded is dispatched per employee with the affected dates.
 */
final class PunchRecorder
{
    public const int CHUNK_SIZE = 1000;

    public function __construct(private readonly PunchQuarantine $quarantine) {}

    /**
     * @param  list<array{fingerprint_id: string, punched_at: CarbonImmutable, raw?: array<string, mixed>|null}>  $punches
     * @return array{inserted: int, duplicate: int, unmatched: int, quarantined: int}
     */
    public function recordFromMachine(array $punches, PunchSource $source, ?string $deviceId = null, ?string $importBatchId = null, ?CarbonImmutable $deviceOfflineSince = null): array
    {
        ['counts' => $counts, 'dates' => $datesByEmployee] = $this->recordWithoutDispatch($punches, $source, $deviceId, $importBatchId, $deviceOfflineSince);

        $this->dispatchRecalculation($datesByEmployee);

        return $counts;
    }

    /**
     * Same as recordFromMachine() but WITHOUT dispatching PunchesRecorded: callers that record in many chunks (file
     * imports) merge the returned dates and call dispatchRecalculation() once at the end. DEVICE punches outside the
     * accepted window are stored QUARANTINED (G-04): not applied, no recalculation; $deviceOfflineSince (the device's
     * last_seen_at before this push) is kept on them so HR sees the offline period.
     *
     * @param  list<array{fingerprint_id: string, punched_at: CarbonImmutable, raw?: array<string, mixed>|null}>  $punches
     * @return array{counts: array{inserted: int, duplicate: int, unmatched: int, quarantined: int}, dates: array<string, list<string>>}
     */
    public function recordWithoutDispatch(array $punches, PunchSource $source, ?string $deviceId = null, ?string $importBatchId = null, ?CarbonImmutable $deviceOfflineSince = null): array
    {
        $counts = ['inserted' => 0, 'duplicate' => 0, 'unmatched' => 0, 'quarantined' => 0];

        if ($punches === []) {
            return ['counts' => $counts, 'dates' => []];
        }

        // Leading zeros of numeric IDs are ignored everywhere (owner decision 2026-11-20).
        $punches = array_map(function (array $p): array {
            $p['fingerprint_id'] = FingerprintId::normalize($p['fingerprint_id']);

            return $p;
        }, $punches);

        /** @var array<string, list<string>> $datesByEmployee */
        $datesByEmployee = [];

        foreach (array_chunk($punches, self::CHUNK_SIZE) as $chunk) {
            DB::transaction(function () use ($chunk, $source, $deviceId, $importBatchId, $deviceOfflineSince, &$counts, &$datesByEmployee): void {
                $fingerprintIds = array_values(array_unique(array_column($chunk, 'fingerprint_id')));

                // Lock first, THEN read the employee map: a concurrent link can't leave these punches unmatched.
                FingerprintLock::acquire($fingerprintIds);

                /** @var array<string, string> $employeeByFingerprint */
                $employeeByFingerprint = Employee::query()->withTrashed()
                    ->whereIn('fingerprint_id', $fingerprintIds)->pluck('id', 'fingerprint_id')->all();

                // G-45: the employees who registered this device or last changed its allow-list.
                $deviceOwners = $source === PunchSource::Device && $deviceId !== null ? $this->deviceOwners($deviceId) : [];
                // G-46: a device not yet approved by a second person: every punch from it is quarantined.
                $devicePending = $source === PunchSource::Device && $deviceId !== null
                    && AttendanceDevice::query()->whereKey($deviceId)->where('approval_status', AttendanceDevice::PENDING)->exists();

                $now = now();
                $rows = [];
                $seen = [];

                foreach ($chunk as $punch) {
                    $key = $punch['fingerprint_id'].'|'.$punch['punched_at']->toIso8601String();

                    if (isset($seen[$key])) {
                        $counts['duplicate']++; // duplicate inside the same chunk

                        continue;
                    }

                    $seen[$key] = true;
                    $quarantine = $devicePending ? 'device_pending' : ($source === PunchSource::Device ? $this->quarantine->reasonFor($punch['punched_at'], CarbonImmutable::instance($now)) : null);
                    $employeeId = $employeeByFingerprint[$punch['fingerprint_id']] ?? null;

                    // G-45: one's own punch through a device one set up waits for ANOTHER HR member.
                    if ($quarantine === null && $employeeId !== null && in_array($employeeId, $deviceOwners, true)) {
                        $quarantine = 'own_device';
                    }
                    $rows[] = [
                        'id' => (string) Str::uuid7(),
                        'employee_id' => $employeeId,
                        'fingerprint_id' => $punch['fingerprint_id'],
                        // Explicit offset: the stored instant never depends on the caller's or the session's time zone.
                        'punched_at' => $punch['punched_at']->format('Y-m-d H:i:sP'),
                        'source' => $source->value,
                        'device_id' => $deviceId,
                        'import_batch_id' => $importBatchId,
                        // Device firmware can send broken bytes: sanitize the VALUES (invalid UTF-8 scrubbed, NUL removed:
                        // PostgreSQL rejects \u0000 in jsonb) before encoding, so the raw copy can never fail a batch.
                        'raw' => isset($punch['raw']) ? json_encode(self::sanitize($punch['raw']), JSON_THROW_ON_ERROR) : null,
                        'quarantined_at' => $quarantine === null ? null : $now,
                        'quarantine_reason' => $quarantine,
                        'quarantine_device_offline_since' => $quarantine === null ? null : $deviceOfflineSince?->format('Y-m-d H:i:sP'),
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];
                }

                // One multi-row INSERT … ON CONFLICT DO NOTHING; the returned rows are the ones actually inserted.
                $inserted = $this->insertIgnoringDuplicates($rows);
                $counts['duplicate'] += count($rows) - count($inserted);

                foreach ($inserted as $row) {
                    $counts['inserted']++;

                    if ($row->quarantined_at !== null) {
                        $counts['quarantined']++; // waits for HR (G-04): no attendance effect yet

                        continue;
                    }

                    if ($row->employee_id === null) {
                        $counts['unmatched']++;

                        continue;
                    }

                    $datesByEmployee[(string) $row->employee_id][] = CarbonImmutable::parse((string) $row->punched_at)
                        ->setTimezone(config()->string('app.timezone'))->toDateString();
                }
            });
        }

        return ['counts' => $counts, 'dates' => $datesByEmployee];
    }

    /**
     * Tell the calculator that these employees' dates changed (manual punches, corrections, linking, voiding).
     *
     * @param  array<string, list<string>>  $datesByEmployee  employee id => Y-m-d dates
     */
    public function dispatchRecalculation(array $datesByEmployee): void
    {
        foreach ($datesByEmployee as $employeeId => $dates) {
            PunchesRecorded::dispatch($employeeId, array_values(array_unique($dates)));
        }
    }

    /**
     * G-45: employee ids of the users who registered the device or last changed its allow-list.
     *
     * @return list<string>
     */
    private function deviceOwners(string $deviceId): array
    {
        $device = AttendanceDevice::query()->find($deviceId);

        if (! $device instanceof AttendanceDevice) {
            return [];
        }

        $userIds = array_values(array_filter([$device->registered_by_user_id, $device->allowed_ips_changed_by_user_id]));

        if ($userIds === []) {
            return [];
        }

        return array_values(array_filter(User::query()->whereKey($userIds)->pluck('employee_id')->all(), is_string(...)));
    }

    /**
     * @param  array<mixed>  $raw
     * @return array<mixed>
     */
    private static function sanitize(array $raw): array
    {
        array_walk_recursive($raw, function (mixed &$value): void {
            if (is_string($value)) {
                $value = str_replace("\0", '', mb_scrub($value, 'UTF-8'));
            }
        });

        return $raw;
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return list<object{employee_id: ?string, punched_at: string, quarantined_at: ?string}>
     */
    private function insertIgnoringDuplicates(array $rows): array
    {
        if ($rows === []) {
            return [];
        }

        $columns = array_keys($rows[0]);
        $placeholders = implode(',', array_fill(0, count($rows), '('.implode(',', array_fill(0, count($columns), '?')).')'));
        $bindings = [];

        foreach ($rows as $row) {
            foreach ($columns as $column) {
                $bindings[] = $row[$column];
            }
        }

        /** @var list<object{employee_id: ?string, punched_at: string, quarantined_at: ?string}> $inserted */
        $inserted = DB::select(
            'INSERT INTO attendance_punches ('.implode(',', $columns).') VALUES '.$placeholders
            .' ON CONFLICT DO NOTHING RETURNING employee_id, punched_at, quarantined_at',
            $bindings,
        );

        return $inserted;
    }
}
