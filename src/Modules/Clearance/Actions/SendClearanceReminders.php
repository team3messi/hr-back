<?php

declare(strict_types=1);

namespace Modules\Clearance\Actions;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Modules\Calendar\Exceptions\NoWorkingDayFound;
use Modules\Calendar\Services\WorkCalendar;
use Modules\Clearance\Enums\ClearanceStatus;
use Modules\Clearance\Events\ClearanceReminderDue;
use Modules\Clearance\Models\Clearance;
use Modules\Shared\Services\Settings;

/**
 * Daily (§3.6): an incomplete (open / reopened) clearance is reminded N working days after it opened (or after its
 * last reminder), then every N working days until complete (setting clearance_reminder_working_days, default 3).
 * Stamped under the row lock, so a second run on the same day sends nothing.
 */
final readonly class SendClearanceReminders
{
    public function __construct(private WorkCalendar $calendar, private Settings $settings) {}

    public function handle(?CarbonImmutable $today = null): int
    {
        $today ??= CarbonImmutable::today();
        $value = $this->settings->get('clearance_reminder_working_days');
        $every = is_int($value) && $value > 0 ? $value : 3;
        $sent = 0;

        Clearance::query()->whereIn('status', [ClearanceStatus::Open, ClearanceStatus::Reopened])
            ->chunkById(200, function ($clearances) use ($today, $every, &$sent): void {
                foreach ($clearances as $clearance) {
                    $since = CarbonImmutable::parse(($clearance->last_reminded_at ?? $clearance->opened_at)->toDateString());

                    try {
                        $due = $this->calendar->addWorkingDays($since, $every);
                    } catch (NoWorkingDayFound) {
                        continue;
                    }

                    if ($today->lessThan($due)) {
                        continue;
                    }

                    $stamped = DB::transaction(function () use ($clearance, $since): bool {
                        $locked = Clearance::query()->whereKey($clearance->id)->lockForUpdate()->first();

                        if (! $locked instanceof Clearance || $locked->status === ClearanceStatus::Complete) {
                            return false;
                        }

                        // Another run stamped it meanwhile: nothing to send.
                        $current = $locked->last_reminded_at ?? $locked->opened_at;

                        if (! CarbonImmutable::parse($current->toDateString())->equalTo($since)) {
                            return false;
                        }

                        $locked->forceFill(['last_reminded_at' => now()])->save();

                        return true;
                    });

                    if ($stamped) {
                        Event::dispatch(new ClearanceReminderDue($clearance->id));
                        $sent++;
                    }
                }
            });

        return $sent;
    }
}
