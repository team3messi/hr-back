<?php

declare(strict_types=1);

namespace Modules\Attendance\Services\Import;

use Illuminate\Support\Facades\DB;
use Modules\Attendance\Models\AttendancePunch;
use Modules\Attendance\Services\FingerprintLock;
use Modules\Attendance\Services\PunchRecorder;
use Modules\Employees\Models\Employee;
use Modules\Shared\Support\FingerprintId;

/**
 * T8: gives an employee the unmatched (non-voided) punches recorded under their fingerprint ID. Used when HR links an
 * ID from the unmatched list and when an employee's fingerprint ID is set on the profile.
 *
 * - Holds the FingerprintLock for the (normalized) ID, so no punch for it can be stored unmatched meanwhile.
 * - Stored IDs are compared normalized as well ('0007' = '7'), in case of legacy values.
 * - Each punch is updated through Eloquent, so the audit log records exactly which punches were assigned.
 * - Recalculation of the affected dates is dispatched after commit (PunchesRecorded is ShouldDispatchAfterCommit).
 */
final class UnmatchedPunchAssigner
{
    /** FingerprintId::normalize() in SQL (digits-only: no leading zeros; otherwise trimmed). */
    public const string NORMALIZED_SQL = "(CASE WHEN btrim(fingerprint_id) ~ '^[0-9]+\$' THEN coalesce(nullif(ltrim(btrim(fingerprint_id), '0'), ''), '0') ELSE btrim(fingerprint_id) END)";

    public function __construct(private readonly PunchRecorder $recorder) {}

    /** @return array{linked: int, dates: list<string>} */
    public function assign(Employee $employee, string $fingerprintId): array
    {
        $fingerprintId = FingerprintId::normalize($fingerprintId);

        [$linked, $dates] = DB::transaction(function () use ($employee, $fingerprintId): array {
            FingerprintLock::acquire([$fingerprintId]);

            $punches = AttendancePunch::query()
                ->unmatched()
                ->whereRaw(self::NORMALIZED_SQL.' = ?', [$fingerprintId])
                ->orderBy('punched_at')
                ->lockForUpdate()
                ->get();

            $dates = [];

            foreach ($punches as $punch) {
                $punch->update(['employee_id' => $employee->id]);
                $dates[] = $punch->punched_at->setTimezone(config()->string('app.timezone'))->toDateString();
            }

            $dates = array_values(array_unique($dates));

            if ($dates !== []) {
                $this->recorder->dispatchRecalculation([$employee->id => $dates]);
            }

            return [$punches->count(), $dates];
        });

        return ['linked' => $linked, 'dates' => $dates];
    }
}
