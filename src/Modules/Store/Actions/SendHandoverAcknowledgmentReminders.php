<?php

declare(strict_types=1);

namespace Modules\Store\Actions;

use Modules\Store\Events\HandoverAcknowledgmentDue;
use Modules\Store\Models\Handover;

/**
 * K2, daily (store:handover-reminders): every handover its receiver has not acknowledged REMINDER_DAYS calendar days
 * after it was handed over gets a reminder event (the listener tells the receiver at most once a day). Handovers
 * imported as acknowledged on paper are never reminded. Returns the number of handovers due.
 */
final readonly class SendHandoverAcknowledgmentReminders
{
    /** No setting exists for this delay: 2 calendar days, as agreed for the notifications build (2026-11-24). */
    public const int REMINDER_DAYS = 2;

    public function handle(): int
    {
        $due = 0;

        Handover::query()
            ->whereNull('acknowledged_at')
            ->where('acknowledged_on_paper', false)
            ->where('handed_over_at', '<=', now()->subDays(self::REMINDER_DAYS))
            ->orderBy('handed_over_at')
            ->orderBy('id')
            ->pluck('id')
            ->each(function (string $id) use (&$due): void {
                HandoverAcknowledgmentDue::dispatch($id);
                $due++;
            });

        return $due;
    }
}
