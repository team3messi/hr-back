<?php

declare(strict_types=1);

/*
 * BYPASS PROBE (re-verification of H-17 / P-B09 / G-16). Target area: tests/Security/Leave/.
 * Scenario: the H-17 fix masks the restricted type and other approvers' notes in LeaveRequestResource, balances,
 * calendar and the department report, but the employee-file request history is a separate surface:
 * src/Modules/Requests/Actions/ListEmployeeRequestHistory.php:98-99 lets the employee's manager read every type,
 * :190 sets `title` = $leaveType->name ("إجازة مرضية") and :247 returns the last approver's step note (HR's medical
 * note) in `decision.note`. GET /employees/{id}/request-history as the manager → 200 with both.
 * Safe: the manager sees "leave" (no restricted id/code/name) and never HR's note. Fails while the bypass works.
 */

use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Modules\Leave\Models\LeaveRequest;
use Modules\Workflow\Services\ApprovalEngine;

require_once dirname(__DIR__, 2).'/Feature/Leave/Support/helpers.php';

beforeEach(function () {
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
    lvSetup();
    $this->travelTo('2026-11-19 10:00:00');
    $this->team = lvTeam();
    $this->sick = lvType('sick');
    expect($this->sick->attachment_restricted)->toBeTrue();
});

it('H-17 bypass: the request history shown to the manager never names the restricted type nor HR\'s note', function () {
    Sanctum::actingAs($this->team['user']);
    $r = $this->postJson('/api/v1/leave-requests', ['leave_type_id' => $this->sick->id, 'starts_on' => '2026-11-22', 'ends_on' => '2026-11-22']);
    expect($r->status())->toBe(201, 'setup: sick leave submission failed: '.$r->getContent());
    $leave = LeaveRequest::query()->findOrFail($r->json('data.id'));

    lvApprove($leave, $this->team['managerUser']);
    $step = $leave->approvalInstance()->firstOrFail()->steps()->where('status', 'pending')->firstOrFail();
    app(ApprovalEngine::class)->approve($step, $this->team['hr'], 'Per hospital report: knee surgery');

    Sanctum::actingAs($this->team['managerUser']);
    $res = $this->getJson("/api/v1/employees/{$this->team['employee']->id}/request-history");
    expect($res->status())->toBeIn([200, 403, 404]);
    if ($res->status() !== 200) {
        return;
    }
    expect($res->json('data'))->not->toBeEmpty('setup: the history lists nothing');
    $body = (string) json_encode($res->json(), JSON_UNESCAPED_UNICODE);
    foreach (array_filter([$this->sick->id, '"'.$this->sick->code.'"', $this->sick->name_ar, $this->sick->name_en]) as $needle) {
        expect(str_contains($body, (string) $needle))->toBeFalse("H-17 bypass: request history reveals the restricted type ({$needle})");
    }
    expect(str_contains($body, 'knee surgery'))->toBeFalse('P-B09 bypass: request history shows HR\'s medical note to the manager');
});
