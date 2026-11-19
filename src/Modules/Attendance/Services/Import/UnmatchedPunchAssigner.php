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
    /**
     * FingerprintId::normalize() in SQL, step for step (keep the two identical):
     * 1. trim FingerprintId::TRIM_CLASS at both ends; 2. Arabic-Indic / Persian digits → ASCII;
     * 3. digits only → leading zeros stripped (all zeros → '0'), otherwise unchanged.
     */
    public const string NORMALIZED_SQL = '(CASE WHEN '.self::DIGITS_SQL." ~ '^[0-9]+$' THEN coalesce(nullif(ltrim(".self::DIGITS_SQL.", '0'), ''), '0') ELSE ".self::DIGITS_SQL.' END)';

    /** FingerprintId::TRIM_CLASS as a PostgreSQL regex bracket body. */
    private const string TRIM_CLASS_SQL = '\\u0009-\\u000D\\u0020\\u00A0\\u1680\\u2000-\\u200F\\u2028\\u2029\\u202F\\u205F\\u3000\\u061C\\uFEFF';

    /** Steps 1 and 2 applied to the fingerprint_id column. */
    private const string DIGITS_SQL = "translate(regexp_replace(fingerprint_id, '^[".self::TRIM_CLASS_SQL.']+|['.self::TRIM_CLASS_SQL."]+$', '', 'g'), '٠١٢٣٤٥٦٧٨٩۰۱۲۳۴۵۶۷۸۹', '01234567890123456789')";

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
