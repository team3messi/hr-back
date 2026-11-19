<?php

declare(strict_types=1);

namespace Modules\Attendance\Actions;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Attendance\Models\AttendancePunch;
use Modules\Attendance\Services\FingerprintLock;
use Modules\Attendance\Services\Import\UnmatchedPunchAssigner;
use Modules\Employees\Models\Employee;
use Modules\Shared\Support\FingerprintId;

/**
 * T8: links a fingerprint ID from the unmatched list to an employee and applies its unmatched punches.
 *
 * - Fingerprint IDs compare normalized (FingerprintId: '0007' = '7'), on both the request and the stored side.
 * - The FingerprintLock for the ID is taken first, so a punch recorded meanwhile can't be stored unmatched.
 * - 422 if the employee has a different ID, another employee (even a deleted one) has it, or there are no unmatched
 *   punches for it.
 * - Sets the employee's (normalized) fingerprint_id when empty (audited), then UnmatchedPunchAssigner assigns the
 *   punches (each audited) and dispatches the recalculation.
 */
final class LinkUnmatchedPunches
{
    public function __construct(private readonly UnmatchedPunchAssigner $assigner) {}

    /** @return array{employee_id: string, fingerprint_id: string, linked_punches: int, dates: list<string>} */
    public function handle(string $fingerprintId, string $employeeId): array
    {
        $fingerprintId = FingerprintId::normalize($fingerprintId);

        $result = DB::transaction(function () use ($fingerprintId, $employeeId): array {
            FingerprintLock::acquire([$fingerprintId]);

            $employee = Employee::query()->whereKey($employeeId)->lockForUpdate()->firstOrFail();
            $current = FingerprintId::normalizeNullable($employee->fingerprint_id);

            if ($current !== null && $current !== $fingerprintId) {
                throw ValidationException::withMessages(['employee_id' => __('attendance_import.employee_has_other_fingerprint')]);
            }

            $holder = Employee::withTrashed()
                ->whereRaw(UnmatchedPunchAssigner::NORMALIZED_SQL.' = ?', [$fingerprintId])
                ->whereKeyNot($employee->id)
                ->first();

            if ($holder !== null) {
                throw ValidationException::withMessages(['fingerprint_id' => __(
                    $holder->trashed() ? 'attendance_import.fingerprint_taken_by_deleted' : 'attendance_import.fingerprint_taken',
                )]);
            }

            $hasUnmatched = AttendancePunch::query()
                ->unmatched()
                ->whereRaw(UnmatchedPunchAssigner::NORMALIZED_SQL.' = ?', [$fingerprintId])
                ->exists();

            if (! $hasUnmatched) {
                throw ValidationException::withMessages(['fingerprint_id' => __('attendance_import.no_unmatched_punches')]);
            }

            if ($current === null) {
                $employee->update(['fingerprint_id' => $fingerprintId]);
            }

            return $this->assigner->assign($employee, $fingerprintId);
        });

        return [
            'employee_id' => $employeeId,
            'fingerprint_id' => $fingerprintId,
            'linked_punches' => $result['linked'],
            'dates' => $result['dates'],
        ];
    }
}
