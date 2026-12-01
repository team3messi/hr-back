<?php

declare(strict_types=1);

namespace Modules\Attendance\Actions;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Attendance\Enums\PunchSource;
use Modules\Attendance\Models\AttendancePunch;
use Modules\Attendance\Services\FingerprintLock;
use Modules\Attendance\Services\Import\UnmatchedPunchAssigner;
use Modules\Attendance\Services\PunchRecorder;
use Modules\Employees\Models\Employee;
use Modules\Identity\Models\User;
use Modules\Shared\Enums\AuditAction;
use Modules\Shared\Services\AuditLogger;
use Modules\Shared\Services\OwnRecordGuard;
use Modules\Shared\Support\FingerprintId;

/**
 * Links, re-links or unlinks a fingerprint ID (the employee's number on the device) to an employee, in one transaction under the
 * FingerprintLock of the ID:
 * - the ID is cleared from any active employee holding it; a DELETED holder blocks (422, restore them or clear their ID first);
 * - the target employee's own different fingerprint ID is replaced (the punches of the old ID stay stored, unmatched);
 * - employee_id of every device / import punch with this ID follows, VOIDED and quarantined ones too, so history stays
 *   consistent (all of it moves; null when unlinking);
 *   manual and correction punches belong to their employee and never move;
 * - the affected days of every employee involved are recalculated after commit.
 * Never touches the punches' times or voids them.
 */
final class RelinkFingerprint
{
    public function __construct(
        private readonly PunchRecorder $recorder,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * `dates` are the days queued for recalculation (every employee involved, sorted).
     *
     * @return array{fingerprint_id: string, employee_id: string|null, linked_punches: int, dates: list<string>}
     */
    public function handle(string $fingerprintId, ?string $employeeId, User $actor): array
    {
        $id = FingerprintId::normalize($fingerprintId);
        $employeeId = $employeeId === null ? null : strtolower($employeeId);

        return DB::transaction(function () use ($id, $employeeId, $actor): array {
            FingerprintLock::acquire([$id]);

            $target = $employeeId === null ? null : Employee::query()->whereKey($employeeId)->lockForUpdate()->firstOrFail();

            $holders = Employee::withTrashed()
                ->whereRaw(UnmatchedPunchAssigner::NORMALIZED_SQL.' = ?', [$id])
                ->lockForUpdate()
                ->get();

            $dates = [];

            foreach ($holders as $holder) {
                if ($target !== null && $holder->is($target)) {
                    continue;
                }

                if ($holder->trashed()) {
                    throw ValidationException::withMessages(['employee_id' => __('attendance_import.fingerprint_taken_by_deleted')]);
                }

                if (OwnRecordGuard::isOwn($actor, $holder->id)) {
                    OwnRecordGuard::markDenied();

                    throw new AuthorizationException;
                }

                $holder->update(['fingerprint_id' => null]);
            }

            if ($target !== null) {
                $previous = FingerprintId::normalizeNullable($target->fingerprint_id);

                if ($previous !== null && $previous !== $id) {
                    // Replacing the employee's other ID: that ID's device punches no longer belong to them.
                    $this->detach($target->id, $previous, $dates);
                }

                if ($previous !== $id) {
                    $target->update(['fingerprint_id' => $id]);
                }
            }

            $moved = $this->move($id, $target?->id, $dates);

            $dates = array_filter($dates, fn (array $days): bool => $days !== []); // nothing moved: nothing to recalculate

            $this->recorder->dispatchRecalculation($dates);

            $this->audit->record(AuditAction::Updated, $target ?? $holders->first(), meta: [
                'event' => 'fingerprint_linked',
                'fingerprint_id' => $id,
                'employee_id' => $target?->id,
                'previous_employee_ids' => $holders->reject(fn (Employee $e): bool => $target !== null && $e->is($target))->pluck('id')->values()->all(),
                'punches_moved' => $moved,
            ]);

            $allDates = array_values(array_unique(array_merge([], ...array_values($dates))));
            sort($allDates);

            return ['fingerprint_id' => $id, 'employee_id' => $target?->id, 'linked_punches' => $moved, 'dates' => $allDates];
        });
    }

    /**
     * Gives every device / import punch with this ID the employee (null = nobody), collecting the dates to recalculate
     * for the old and the new owner.
     *
     * @param  array<string, list<string>>  $dates  employee id => Y-m-d dates (appended)
     */
    private function move(string $id, ?string $employeeId, array &$dates): int
    {
        $query = fn () => AttendancePunch::query()
            ->whereIn('source', [PunchSource::Device->value, PunchSource::Import->value])
            ->whereRaw(UnmatchedPunchAssigner::NORMALIZED_SQL.' = ?', [$id])
            ->where(fn ($q) => $employeeId === null
                ? $q->whereNotNull('employee_id')
                : $q->whereNull('employee_id')->orWhere('employee_id', '!=', $employeeId));

        $this->collectDates($query()->valid(), $employeeId, $dates);

        $oldOwners = $query()->valid()->distinct()->pluck('employee_id')->filter()->all();

        foreach ($oldOwners as $oldOwner) {
            $this->collectDates($query()->valid()->where('employee_id', $oldOwner), (string) $oldOwner, $dates);
        }

        return $query()->update(['employee_id' => $employeeId, 'updated_at' => now()]);
    }

    /**
     * Punches of the employee under a fingerprint ID they no longer have become unmatched.
     *
     * @param  array<string, list<string>>  $dates
     */
    private function detach(string $employeeId, string $oldId, array &$dates): void
    {
        $query = fn () => AttendancePunch::query()
            ->whereIn('source', [PunchSource::Device->value, PunchSource::Import->value])
            ->whereRaw(UnmatchedPunchAssigner::NORMALIZED_SQL.' = ?', [$oldId])
            ->where('employee_id', $employeeId);

        $this->collectDates($query()->valid(), $employeeId, $dates);
        $query()->update(['employee_id' => null, 'updated_at' => now()]);
    }

    /**
     * @param  Builder<AttendancePunch>  $punches
     * @param  array<string, list<string>>  $dates
     */
    private function collectDates($punches, ?string $employeeId, array &$dates): void
    {
        if ($employeeId === null) {
            return;
        }

        $found = (clone $punches)
            ->selectRaw('distinct (punched_at at time zone ?)::date as d', [config()->string('app.timezone')])
            ->pluck('d')
            ->map(fn ($d): string => substr((string) $d, 0, 10))
            ->all();

        $dates[$employeeId] = array_values(array_unique([...($dates[$employeeId] ?? []), ...$found]));
    }
}
