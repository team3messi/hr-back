<?php

declare(strict_types=1);

namespace Modules\Attendance\Actions;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use LogicException;
use Modules\Attendance\Models\AttendancePunch;
use Modules\Attendance\Services\PunchRecorder;
use Modules\Employees\Models\Employee;
use Modules\Identity\Models\User;

/**
 * HR "edits" a punch (T5): the old punch is VOIDED and a new manual punch with the new time is added, both with
 * the reason, in one transaction, so the history is kept. Works on any valid punch of a known employee.
 */
final readonly class ReplaceWithManualPunch
{
    public function __construct(
        private VoidPunch $void,
        private RecordManualPunch $record,
        private PunchRecorder $recorder,
    ) {}

    public function handle(AttendancePunch $punch, User $actor, CarbonImmutable $newTime, string $reason): AttendancePunch
    {
        $replacement = DB::transaction(function () use ($punch, $actor, $newTime, $reason): AttendancePunch {
            $voided = $this->void->void($punch, $actor, $reason);
            $employee = Employee::query()->withTrashed()->findOrFail($voided->employee_id);

            return $this->record->create($actor, $employee, $newTime, $reason);
        });

        $this->recorder->dispatchRecalculation([
            $replacement->employee_id ?? throw new LogicException('A manual punch always has an employee.') => array_values(array_unique([
                ...RecordManualPunch::affectedDates(CarbonImmutable::instance($punch->punched_at)),
                ...RecordManualPunch::affectedDates($newTime),
            ])),
        ]);

        return $replacement;
    }
}
