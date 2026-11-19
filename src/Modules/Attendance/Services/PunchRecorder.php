<?php

declare(strict_types=1);

namespace Modules\Attendance\Services;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Attendance\Enums\PunchSource;
use Modules\Attendance\Events\PunchesRecorded;
use Modules\Employees\Models\Employee;

/**
 * The ONE way to store punches (device, import, manual, correction), so duplicate handling, employee matching and
 * recalculation behave the same everywhere.
 *
 * - Device/import punches are matched to an employee by fingerprint ID; unknown IDs are stored unmatched
 *   (employee_id null, T8). Exact duplicates (same fingerprint ID + time) are silently ignored (T8).
 * - After commit, PunchesRecorded is dispatched per employee with the affected dates.
 */
final class PunchRecorder
{
    /**
     * @param  list<array{fingerprint_id: string, punched_at: CarbonImmutable, raw?: array<string, mixed>|null}>  $punches
     * @return array{inserted: int, duplicate: int, unmatched: int}
     */
    public function recordFromMachine(array $punches, PunchSource $source, ?string $deviceId = null, ?string $importBatchId = null): array
    {
        $counts = ['inserted' => 0, 'duplicate' => 0, 'unmatched' => 0];

        if ($punches === []) {
            return $counts;
        }

        $fingerprintIds = array_values(array_unique(array_map(fn (array $p): string => $p['fingerprint_id'], $punches)));
        /** @var array<string, string> $employeeByFingerprint */
        $employeeByFingerprint = Employee::query()->whereIn('fingerprint_id', $fingerprintIds)->pluck('id', 'fingerprint_id')->all();

        /** @var array<string, list<string>> $datesByEmployee */
        $datesByEmployee = [];

        DB::transaction(function () use ($punches, $source, $deviceId, $importBatchId, $employeeByFingerprint, &$counts, &$datesByEmployee): void {
            foreach ($punches as $punch) {
                $employeeId = $employeeByFingerprint[$punch['fingerprint_id']] ?? null;
                $now = now();

                $inserted = DB::table('attendance_punches')->insertOrIgnore([
                    'id' => (string) Str::uuid7(),
                    'employee_id' => $employeeId,
                    'fingerprint_id' => $punch['fingerprint_id'],
                    'punched_at' => $punch['punched_at'],
                    'source' => $source->value,
                    'device_id' => $deviceId,
                    'import_batch_id' => $importBatchId,
                    'raw' => isset($punch['raw']) ? json_encode($punch['raw'], JSON_THROW_ON_ERROR) : null,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);

                if ($inserted === 0) {
                    $counts['duplicate']++;

                    continue;
                }

                $counts['inserted']++;

                if ($employeeId === null) {
                    $counts['unmatched']++;

                    continue;
                }

                $datesByEmployee[$employeeId][] = $punch['punched_at']->toDateString();
            }
        });

        $this->dispatchRecalculation($datesByEmployee);

        return $counts;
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
}
