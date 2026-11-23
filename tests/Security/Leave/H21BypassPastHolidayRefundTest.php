<?php

declare(strict_types=1);

/*
 * BYPASS PROBE (re-verification of H-21 / H-21+: "shortening into the past stays IMPOSSIBLE; a real mistake is fixed by
 * a manual balance adjustment, audited, never on one's own balance"). Target area: tests/Security/Leave/.
 * Scenario: ShortenLeaveRequest.php:60-65 now refuses a past end date, but the E4 refund path still gives back days
 * already TAKEN: one HR user (schedules.manage, Role.php:47) POST /holidays {starts_on: last Monday}
 * → LeaveEventSubscriber.php:34-40 → RefundNonWorkingDays.php:42-52 refunds every active Pending/Approved leave day
 * on that past date (no lower bound at today), for anyone, the HR user's own leave included. Changing the
 * weekend_days setting does the same for ALL past dates (LeaveEventSubscriber.php:43-48, from = null).
 * Safe (if the project applies H-21+ to this path): the past day stays consumed (or the holiday is refused).
 */

use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Modules\Leave\Models\LeaveRequestDay;

require_once dirname(__DIR__, 2).'/Feature/Leave/Support/helpers.php';

beforeEach(function () {
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
    lvSetup();
    $this->travelTo('2026-11-19 10:00:00'); // Thursday
    $this->team = lvTeam();
});

it('H-21 bypass: a holiday added on a past date never refunds leave days already taken', function () {
    // Ongoing annual leave Mon 16th .. Tue 24th (Friday 20th is the weekend): still "approved", not completed.
    $leave = lvRequest($this->team['employee'], lvType('annual'), ['2026-11-16', '2026-11-17', '2026-11-18', '2026-11-19', '2026-11-21', '2026-11-22', '2026-11-23', '2026-11-24']);
    $before = lvAvailable($this->team['employee'], 'annual');

    Sanctum::actingAs($this->team['hr']);
    $status = $this->postJson('/api/v1/holidays', ['name_ar' => 'عطلة', 'starts_on' => '2026-11-16'])->status();

    $stillTaken = LeaveRequestDay::query()->where('leave_request_id', $leave->id)->whereDate('date', '2026-11-16')->value('is_active');
    expect(in_array($status, [403, 422], true) || ($stillTaken === true && lvAvailable($this->team['employee'], 'annual') === $before))
        ->toBeTrue("H-21 bypass: a past holiday (status {$status}) refunded a day already taken");
});
