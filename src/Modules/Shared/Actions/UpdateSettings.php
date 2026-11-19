<?php

declare(strict_types=1);

namespace Modules\Shared\Actions;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Calendar\Actions\FindSchedulesWithHoursOn;
use Modules\Calendar\Models\WorkSchedule;
use Modules\Shared\Services\Settings;

/**
 * Applies validated setting changes through the Settings service (each change is audit-logged there).
 *
 * Weekend change (owner decision 2026-11-19): refused when a newly added weekend day still has hours
 * in an active schedule's current or future version (P1: no hours on weekend days). The error lists
 * those schedules so HR can change their hours first.
 */
final readonly class UpdateSettings
{
    public function __construct(
        private Settings $settings,
        private FindSchedulesWithHoursOn $schedulesWithHoursOn,
    ) {}

    /**
     * @param  array<string, mixed>  $changes
     * @return array<string, mixed> all settings after the change
     */
    public function handle(array $changes): array
    {
        DB::transaction(function () use ($changes): void {
            if (array_key_exists('weekend_days', $changes) && is_array($changes['weekend_days'])) {
                $this->assertNoHoursOnNewWeekendDays($changes['weekend_days']);
            }

            foreach ($changes as $key => $value) {
                $this->settings->set($key, $value);
            }
        });

        return $this->settings->all();
    }

    /** @param  array<mixed>  $weekendDays */
    private function assertNoHoursOnNewWeekendDays(array $weekendDays): void
    {
        $added = array_values(array_diff(
            array_filter($weekendDays, is_int(...)),
            $this->settings->weekendDays(),
        ));

        $schedules = $this->schedulesWithHoursOn->handle($added);

        if ($schedules->isEmpty()) {
            return;
        }

        throw ValidationException::withMessages([
            'weekend_days' => [
                __('calendar.weekend_has_hours'),
                ...$schedules->map(fn (WorkSchedule $schedule): string => __('calendar.weekend_schedule_item', [
                    'name' => $schedule->name,
                    'id' => $schedule->id,
                ]))->all(),
            ],
        ]);
    }
}
