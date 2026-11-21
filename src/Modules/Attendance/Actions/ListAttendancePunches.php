<?php

declare(strict_types=1);

namespace Modules\Attendance\Actions;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Modules\Attendance\Models\AttendancePunch;
use Modules\Employees\Models\Employee;

/**
 * An employee's punches whose time falls in the range (from 00:00 of $from to the end of $to, plus the next
 * morning so night-shift check-outs of $to are included), voided ones too (flagged in the resource), oldest first.
 */
final class ListAttendancePunches
{
    /** Hours after the end of $to still shown (night-shift check-outs belong to the start day, A4). */
    public const int NEXT_MORNING_HOURS = 12;

    /** @return Collection<int, AttendancePunch> */
    public function handle(Employee $employee, CarbonImmutable $from, CarbonImmutable $to): Collection
    {
        return AttendancePunch::query()
            ->where('employee_id', $employee->id)
            // Quarantined device punches (G-04) aren't the employee's punches until HR releases them (voided stay listed).
            ->where(fn ($q) => $q->whereNull('quarantined_at')->orWhereNotNull('quarantine_released_at')->orWhereNotNull('voided_at'))
            ->where('punched_at', '>=', $from->startOfDay())
            ->where('punched_at', '<', $to->addDay()->startOfDay()->addHours(self::NEXT_MORNING_HOURS))
            ->orderBy('punched_at')
            ->orderBy('id')
            ->get();
    }
}
