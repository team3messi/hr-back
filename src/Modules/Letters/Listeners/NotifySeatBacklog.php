<?php

declare(strict_types=1);

namespace Modules\Letters\Listeners;

use Modules\Identity\Events\ProtectedRolesChanged;
use Modules\Identity\Services\SeatBacklogNotice;
use Modules\Letters\Enums\ThankYouStatus;
use Modules\Letters\Enums\WarningStatus;
use Modules\Letters\Models\ThankYouLetter;
use Modules\Letters\Models\Warning;
use Modules\Letters\Policies\LetterAccess;

/** V20: a filled CEO / Deputy CEO seat → the new holder hears how many warnings / thank-you letters wait for them. */
final readonly class NotifySeatBacklog
{
    public function __construct(private SeatBacklogNotice $notice, private LetterAccess $access) {}

    public function handle(ProtectedRolesChanged $event): void
    {
        $filled = $this->notice->filledSeat($event);

        if ($filled === null) {
            return;
        }

        $holder = $filled['holder'];

        $warnings = Warning::query()->with('employee.user')->where('status', WarningStatus::Proposed)->get()
            ->filter(fn (Warning $w): bool => $this->access->canDecideWarning($holder, $w))->count();
        $this->notice->send($holder, $filled['seat'], 'letters.seat_backlog_warnings', $warnings, 'letters.notifications.seat_backlog_warnings', '/warnings');

        $letters = ThankYouLetter::query()->where('status', ThankYouStatus::Draft)->get()
            ->filter(fn (ThankYouLetter $l): bool => $this->access->canApproveThankYou($holder, $l))->count();
        $this->notice->send($holder, $filled['seat'], 'letters.seat_backlog_thank_you', $letters, 'letters.notifications.seat_backlog_thank_you', '/thank-you-letters');
    }
}
