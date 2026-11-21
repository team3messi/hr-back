<?php

declare(strict_types=1);

namespace Modules\DepartmentReports\Services;

use Carbon\CarbonImmutable;
use Modules\Calendar\Services\WorkCalendar;
use Modules\Shared\Services\Settings;

/**
 * The cycle dates (M1, M9) from WorkCalendar: weekends and official holidays never count.
 *  - last working day of month M (the combined alert);
 *  - deadline = working day N of month M+1 (N = performance_deadline_working_days, default 3);
 *  - escalation day = the next working day after the deadline ("day 4").
 */
final readonly class CycleCalendar
{
    public function __construct(
        private WorkCalendar $calendar,
        private Settings $settings,
    ) {}

    public function lastWorkingDay(int $year, int $month): CarbonImmutable
    {
        $first = CarbonImmutable::parse(sprintf('%04d-%02d-01', $year, $month));

        return $this->calendar->addWorkingDays($first->endOfMonth()->startOfDay()->addDay(), -1);
    }

    public function deadline(int $year, int $month): CarbonImmutable
    {
        $lastDay = CarbonImmutable::parse(sprintf('%04d-%02d-01', $year, $month))->endOfMonth()->startOfDay();

        return $this->calendar->addWorkingDays($lastDay, $this->deadlineDays());
    }

    public function escalationDay(int $year, int $month): CarbonImmutable
    {
        return $this->calendar->addWorkingDays($this->deadline($year, $month), 1);
    }

    /** $date + $days working days. */
    public function deadlineAfter(CarbonImmutable $date, int $days): CarbonImmutable
    {
        return $this->calendar->addWorkingDays($date, $days);
    }

    public function isWorkingDay(CarbonImmutable $date): bool
    {
        return $this->calendar->isWorkingDay($date);
    }

    /** "HH:MM" from which the month-end alert is sent (performance_alert_time, default 10:00). */
    public function alertTime(): string
    {
        return $this->time('performance_alert_time', '10:00');
    }

    /** "HH:MM" of the daily reminders (performance_reminder_time, default 09:00, V14). */
    public function reminderTime(): string
    {
        return $this->time('performance_reminder_time', '09:00');
    }

    /** "HH:MM" of the escalation on the escalation day (performance_escalation_time, default 09:30, V14). */
    public function escalationTime(): string
    {
        return $this->time('performance_escalation_time', '09:30');
    }

    /** Working days after submission before the acknowledgment reminder (default 2, V14). */
    public function acknowledgmentReminderDays(): int
    {
        $days = $this->setting('performance_acknowledgment_reminder_working_days');

        return is_int($days) && $days > 0 ? $days : 2;
    }

    private function time(string $key, string $default): string
    {
        $time = $this->setting($key);

        return is_string($time) && preg_match('/^\d{2}:\d{2}$/', $time) === 1 ? $time : $default;
    }

    public function deadlineDays(): int
    {
        $days = $this->setting('performance_deadline_working_days');

        return is_int($days) && $days > 0 ? $days : 3;
    }

    private function setting(string $key): mixed
    {
        // The settings exist from the Phase 6 migration on; older installations fall back to the defaults.
        return array_key_exists($key, $this->settings->all()) ? $this->settings->get($key) : null;
    }
}
