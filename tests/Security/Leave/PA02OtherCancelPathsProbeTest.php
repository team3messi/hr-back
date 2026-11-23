<?php

declare(strict_types=1);

/*
 * BYPASS PROBE (re-verification of P-A02). Target: tests/Security/Leave/.
 * Fix: Leave/Actions/CancelLeaveRequest.php:58 audits the HTTP cancel of HR-recorded leave (no approval instance).
 * Other paths that cancel / refund HR-recorded leave still leave NO trace on the leave (no instance → no timeline event,
 * no audit row):
 * 1. Leave/Actions/HandleEmployeeTermination.php:55 — future HR-recorded leave of a terminated employee is set Cancelled
 * and refunded (system actor). The termination itself is audited elsewhere, so this may be accepted as Info.
 * 2. Leave/Actions/RefundNonWorkingDays.php:109 — a holiday added over HR-recorded leave refunds the days; the timeline
 * event is written only when an instance exists (:113), so nothing records the refund on recorded leave.
 * SAFE (docs/security/audit-2026-11.md §6.1 "an audit row (actor, reason, days)"): an audit_logs row whose subject is the leave request,
 * carrying the cancelled / refunded dates. Verdict suggestion: Info / owner choice (system-driven, no human actor).
 */

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Modules\Calendar\Models\Holiday;
use Modules\Leave\Actions\HandleEmployeeTermination;
use Modules\Leave\Actions\RefundNonWorkingDays;
use Modules\Leave\Enums\LeaveRequestStatus;
use Modules\Shared\Models\AuditLog;

require_once dirname(__DIR__, 2).'/Feature/Leave/Support/helpers.php';

beforeEach(function () {
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
    $this->travelTo('2026-11-19 10:00:00'); // Thursday
    lvSetup();
    $this->team = lvTeam();
});

function pa02bTrail(string $leaveId): string
{
    return AuditLog::query()->where('subject_id', $leaveId)->get()
        ->map(fn (AuditLog $row): string => (string) json_encode([$row->action, $row->old_values, $row->new_values, $row->meta]))->implode(' ');
}

it('P-A02 bypass: termination cancelling HR-recorded leave leaves an audit trail on the leave', function () {
    $leave = lvRequest($this->team['employee'], lvType('annual'), ['2026-11-24', '2026-11-25']);
    expect($leave->approvalInstance()->exists())->toBeFalse();

    app(HandleEmployeeTermination::class)->handle($this->team['employee']->id, CarbonImmutable::parse('2026-11-20'));

    expect($leave->refresh()->status)->toBe(LeaveRequestStatus::Cancelled)
        ->and(pa02bTrail($leave->id))->toContain('2026-11-24');
});

it('P-A02 bypass: a holiday refunding HR-recorded leave leaves an audit trail on the leave', function () {
    $leave = lvRequest($this->team['employee'], lvType('annual'), ['2026-11-24', '2026-11-25']);
    // A holiday is assumed already saved on 2026-11-24 by the calendar; the refund action is driven directly.
    Holiday::factory()->create(['starts_on' => '2026-11-24', 'ends_on' => '2026-11-24']);

    app(RefundNonWorkingDays::class)->handle('2026-11-24', '2026-11-24', 'holiday'); // may already have run on the holiday event
    expect($leave->refresh()->days()->where('is_active', true)->whereDate('date', '2026-11-24')->exists())->toBeFalse('setup: the day was not refunded');
    expect(pa02bTrail($leave->id))->toContain('2026-11-24');
});
