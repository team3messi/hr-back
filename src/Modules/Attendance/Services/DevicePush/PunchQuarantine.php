<?php

declare(strict_types=1);

namespace Modules\Attendance\Services\DevicePush;

use Carbon\CarbonImmutable;
use Modules\Calendar\Exceptions\NoWorkingDayFound;
use Modules\Calendar\Services\WorkCalendar;
use Modules\Shared\Services\Settings;

/**
 * Security audit G-04 / H-16: a DEVICE punch outside the accepted window is stored but quarantined (ignored by every
 * attendance calculation) until HR releases or voids it:
 *  - backdated: its day is older than the fingerprint-correction window (attendance_correction_window_working_days
 *    working days: the same period an employee has to fix a day), so a forged back-dated punch can't rewrite history;
 *  - future: more than FUTURE_SKEW_MINUTES ahead of the server clock;
 *  - own_device (G-45, set by PunchRecorder): the employee's own user registered the device or last changed its
 *    allow-list, so the punch waits for ANOTHER HR member.
 */
final class PunchQuarantine
{
    public const int FUTURE_SKEW_MINUTES = 10;

    /** @var array<string, bool> "punch day|reference day" → still inside the window, for this request */
    private array $openDays = [];

    public function __construct(
        private readonly WorkCalendar $calendar,
        private readonly Settings $settings,
    ) {}

    /** 'backdated' | 'future', or null when the punch is accepted. */
    public function reasonFor(CarbonImmutable $punchedAt, CarbonImmutable $now): ?string
    {
        if ($punchedAt->greaterThan($now->addMinutes(self::FUTURE_SKEW_MINUTES))) {
            return 'future';
        }

        $day = $punchedAt->setTimezone(config()->string('app.timezone'))->startOfDay();

        return ($this->openDays[$day->toDateString().'|'.$now->toDateString()] ??= $this->stillOpen($day, $now)) ? null : 'backdated';
    }

    /** The day's correction window (end of its Nth working day after it) hasn't ended yet. */
    private function stillOpen(CarbonImmutable $day, CarbonImmutable $now): bool
    {
        $days = $this->settings->get('attendance_correction_window_working_days');

        try {
            $deadline = $this->calendar->addWorkingDays($day, is_int($days) ? $days : 3)->endOfDay();
        } catch (NoWorkingDayFound) {
            return false; // no working day to count: treated as closed, so HR reviews it
        }

        return $now->lessThanOrEqualTo($deadline);
    }
}
