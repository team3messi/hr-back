<?php

declare(strict_types=1);

/*
 * SECURITY EXPLOIT SPEC (Low items). Target: tests/Security/Leave/.
 * P-A02: cancelling HR-recorded leave (an approved LeaveRequest with NO approval instance) refunds the days with nothing
 * audited: Leave/Actions/CancelLeaveRequest.php sets status Cancelled + refundDays and only dispatches the
 * LeaveCancelled event; LeaveRequest is not Auditable and no AuditLogger call exists on this path.
 * SAFE BEHAVIOUR (docs/security/audit-2026-11.md §6.1): "an audit row (actor, reason, days)". Observable: an audit_logs row whose
 * subject is the leave request, actor_user_id = the canceller, and whose old/new/meta values contain the reason and
 * the cancelled days. Contract note: the action name (e.g. leave_cancelled) and the exact JSON keys are the developer's
 * choice; the test only requires the reason text and the first cancelled date (or a `days`/`amount` key) in the row.
 *
 * P-B16 (attachments to a closed leave): ALREADY FIXED in the current code — Leave/Actions/AddLeaveAttachment.php
 * accepts a file only while the request is pending or approved (`leave.attachment_closed` otherwise). The untagged
 * guard keeps that: HR (leave.record_any_date) uploading to a completed / cancelled / rejected leave → 422, nothing stored.
 */

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Modules\Leave\Enums\LeaveRequestStatus;
use Modules\Requests\Models\RequestAttachment;
use Modules\Requests\Services\AttachmentStore;
use Modules\Shared\Models\AuditLog;

require_once dirname(__DIR__, 2).'/Feature/Leave/Support/helpers.php';

beforeEach(function () {
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
    $this->travelTo('2026-11-19 10:00:00'); // Thursday
    lvSetup();
    $this->team = lvTeam();
});

it('P-A02: cancelling HR-recorded leave writes an audit row (actor, reason, days)', function () {
    $leave = lvRequest($this->team['employee'], lvType('annual'), ['2026-11-24', '2026-11-25']); // approved, no instance
    expect($leave->approvalInstance()->exists())->toBeFalse();

    Sanctum::actingAs($this->team['hr']);
    $this->postJson("/api/v1/leave-requests/{$leave->id}/cancel", ['reason' => 'Trip called off pa02'])->assertOk();
    expect($leave->refresh()->status)->toBe(LeaveRequestStatus::Cancelled);

    $rows = AuditLog::query()->where('subject_id', $leave->id)->where('actor_user_id', $this->team['hr']->id)->get();
    expect($rows)->not->toBeEmpty('P-A02: no audit row for the cancellation of HR-recorded leave');

    $json = $rows->map(fn (AuditLog $row): string => (string) json_encode([$row->old_values, $row->new_values, $row->meta]))->implode(' ');
    expect($json)->toContain('Trip called off pa02')
        ->and(str_contains($json, '2026-11-24') || str_contains($json, '"days"') || str_contains($json, '"amount"'))
        ->toBeTrue('P-A02: the audit row does not record the cancelled days');
});

it('P-B16 guard: no attachment can be added to a closed leave', function (LeaveRequestStatus $status) {
    Storage::fake(AttachmentStore::DISK);
    $leave = lvRequest($this->team['employee'], lvType('annual'), ['2026-11-10', '2026-11-11'], $status);

    Sanctum::actingAs($this->team['hr']);
    $this->postJson("/api/v1/leave-requests/{$leave->id}/attachments", ['file' => UploadedFile::fake()->create('late.pdf', 20, 'application/pdf')])
        ->assertUnprocessable();

    expect(RequestAttachment::query()->count())->toBe(0);
})->with([
    'completed' => [LeaveRequestStatus::Completed],
    'cancelled' => [LeaveRequestStatus::Cancelled],
    'rejected' => [LeaveRequestStatus::Rejected],
]);
