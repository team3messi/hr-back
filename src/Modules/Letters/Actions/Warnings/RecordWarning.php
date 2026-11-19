<?php

declare(strict_types=1);

namespace Modules\Letters\Actions\Warnings;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Calendar\Services\WorkCalendar;
use Modules\Identity\Models\User;
use Modules\Letters\Enums\WarningStatus;
use Modules\Letters\Events\WarningRecorded;
use Modules\Letters\Models\Warning;

/** G4: HR records the case: the employee is notified and may respond within 3 WORKING days (WorkCalendar, #10). */
final readonly class RecordWarning
{
    public const int RESPONSE_WORKING_DAYS = 3;

    public function __construct(private WorkCalendar $calendar) {}

    public function handle(Warning $warning, User $hr): Warning
    {
        return DB::transaction(function () use ($warning, $hr): Warning {
            $warning = Warning::query()->lockForUpdate()->findOrFail($warning->id);

            if ($warning->status !== WarningStatus::Recommended) {
                throw ValidationException::withMessages(['warning' => __('letters.wrong_status')]);
            }

            if ($hr->employee_id === $warning->employee_id) {
                throw ValidationException::withMessages(['warning' => __('letters.warning_self')]);
            }

            $warning->update([
                'status' => WarningStatus::Recorded,
                'recorded_by_user_id' => $hr->id,
                'recorded_at' => now(),
                'response_due_on' => $this->calendar->addWorkingDays(now()->startOfDay(), self::RESPONSE_WORKING_DAYS)->toDateString(),
            ]);

            WarningRecorded::dispatch($warning->id);

            return $warning;
        });
    }
}
