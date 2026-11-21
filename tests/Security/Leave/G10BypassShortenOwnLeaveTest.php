<?php

declare(strict_types=1);

/*
 * BYPASS PROBE (re-verification, belongs in tests/Security/Leave/). G-10 lists "shorten its own leave": NOT fixed.
 * LeaveRequestPolicy::shorten (Leave/Policies/LeaveRequestPolicy.php:38-41) = leave.record_any_date only; the new H-21
 * check (ShortenLeaveRequest.php:60-65) limits PAST refunds, not self-action. Scenario: an HR member shortens their own
 * approved leave and the days come back to their own balance. Safe (H-04): 403. (Owner may decide future-only
 * self-shortening is acceptable; then drop this probe.)
 */

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Modules\Leave\Models\LeaveRequest;

require_once dirname(__DIR__, 2).'/Feature/Leave/Support/helpers.php';

beforeEach(function () {
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
    lvSetup();
    Storage::fake('local');
    $this->travelTo('2026-11-19 10:00:00');
    $this->team = lvTeam();
});

it('G-10: an HR member cannot shorten their own leave', function () {
    Sanctum::actingAs($this->team['user']);
    $id = $this->postJson('/api/v1/leave-requests', ['leave_type_id' => lvType('annual')->id, 'starts_on' => '2026-11-22', 'ends_on' => '2026-11-26'])->assertCreated()->json('data.id');
    $request = LeaveRequest::query()->findOrFail($id);
    lvApprove($request, $this->team['managerUser']);
    lvApprove($request, $this->team['hr']);

    $self = $this->team['user']->fresh();
    $self->assignRole('hr'); // the requester is (also) an HR member
    Sanctum::actingAs($self);

    $this->postJson("/api/v1/leave-requests/{$request->id}/shorten", ['ends_on' => '2026-11-23'])->assertForbidden();
});
