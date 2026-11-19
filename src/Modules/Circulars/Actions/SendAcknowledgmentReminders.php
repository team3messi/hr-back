<?php

declare(strict_types=1);

namespace Modules\Circulars\Actions;

use Carbon\CarbonImmutable;
use Modules\Calendar\Exceptions\NoWorkingDayFound;
use Modules\Calendar\Services\WorkCalendar;
use Modules\Circulars\Events\CircularAckReminder;
use Modules\Circulars\Models\CircularRecipient;
use Modules\Employees\Enums\EmployeeStatus;
use Modules\Employees\Models\Employee;

/**
 * Daily (decision #14): a recipient who has not acknowledged a mandatory, non-withdrawn circular is reminded
 * 2 working days after publication, then every 2 working days while pending.
 */
final readonly class SendAcknowledgmentReminders
{
    public const int EVERY_WORKING_DAYS = 2;

    public function __construct(private WorkCalendar $calendar) {}

    public function handle(?CarbonImmutable $today = null): int
    {
        $today ??= CarbonImmutable::today();
        $sent = 0;

        // Terminated recipients are never reminded (they stay recorded as not acknowledged).
        CircularRecipient::query()
            ->whereNull('acknowledged_at')
            ->whereHas('circular', fn ($c) => $c->where('requires_acknowledgment', true)->whereNull('withdrawn_at'))
            ->whereIn('employee_id', Employee::query()->select('id')->where('status', EmployeeStatus::Active))
            ->with('circular')
            ->chunkById(200, function ($recipients) use ($today, &$sent): void {
                foreach ($recipients as $recipient) {
                    $since = CarbonImmutable::parse(($recipient->last_reminded_at ?? $recipient->circular->published_at)->toDateString());

                    try {
                        $due = $this->calendar->addWorkingDays($since, self::EVERY_WORKING_DAYS);
                    } catch (NoWorkingDayFound) {
                        continue;
                    }

                    if ($today->greaterThanOrEqualTo($due)) {
                        $recipient->update(['last_reminded_at' => now()]);
                        CircularAckReminder::dispatch($recipient->id);
                        $sent++;
                    }
                }
            });

        return $sent;
    }
}
