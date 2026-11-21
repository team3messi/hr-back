<?php

declare(strict_types=1);

/*
 * SECURITY EXPLOIT SPEC (Phase 2). G-16 / P-B10 / P-B09 + owner decision H-17:
 * "The manager (first-stage approver) sees 'leave', never the restricted type; HR and the employee see it. Apply the
 * same rule to the leave_attachment_missing notification and to approval step notes (P-B09)."
 * Restricted type = attachment_restricted (seeded: sick, maternity). A safe response to a manager contains neither the
 * restricted type's id, code nor names (it may say "leave"). Tests tagged security-spec FAIL on d2b4500; untagged ones
 * are guards that already pass (calendar, HR and employee still see the type).
 */

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Modules\DepartmentReports\Sections\LeaveSection;
use Modules\Leave\Events\LeaveAttachmentMissing;
use Modules\Leave\Models\LeaveRequest;
use Modules\Leave\Models\LeaveType;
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

/** Fails the test if $body reveals the restricted type (id, code or either name). */
function assertNoRestrictedType(string $body, LeaveType $type, string $where): void
{
    $decoded = json_decode($body, true);
    $body = $decoded === null ? $body : (string) json_encode($decoded, JSON_UNESCAPED_UNICODE); // compare real text, not \u escapes
    foreach (array_filter([$type->id, '"'.$type->code.'"', $type->name_ar, $type->name_en]) as $needle) {
        expect(str_contains($body, (string) $needle))->toBeFalse("H-17: {$where} reveals the restricted leave type to a manager ({$needle})");
    }
}

/** The employee submits a 1-day sick leave through the API (pending at the manager step). */
function sickViaApi(array $team, LeaveType $sick, string $date = '2026-11-22'): LeaveRequest
{
    Sanctum::actingAs($team['user']);
    /** @var TestResponse $r */
    $r = test()->postJson('/api/v1/leave-requests', ['leave_type_id' => $sick->id, 'starts_on' => $date, 'ends_on' => $date]);
    expect($r->status())->toBe(201, 'setup: sick leave submission failed: '.$r->getContent());

    return LeaveRequest::query()->findOrFail($r->json('data.id'));
}

it('H-17 / P-B10: GET leave-requests (manager list) never shows the restricted type', function () {
    lvRequest($this->team['employee'], $this->sick, ['2026-11-10']);
    Sanctum::actingAs($this->team['managerUser']);

    $r = $this->getJson('/api/v1/leave-requests')->assertOk();
    expect($r->json('data'))->not->toBeEmpty();
    assertNoRestrictedType($r->getContent(), $this->sick, 'the leave list');
});

it('H-17 / P-B10: a manager cannot filter subordinates\' leave by a restricted type', function () {
    lvRequest($this->team['employee'], $this->sick, ['2026-11-10']);
    lvRequest($this->team['employee'], lvType('annual'), ['2026-11-11']);
    Sanctum::actingAs($this->team['managerUser']);

    // Safe: the restricted filter is ignored (both leaves listed) or refused (403/422); never "only the sick ones".
    $r = $this->getJson("/api/v1/leave-requests?leave_type_id={$this->sick->id}");
    expect($r->status() !== 200 || count($r->json('data')) !== 1)->toBeTrue('H-17: the restricted-type filter isolates sick leave');
});

it('H-17 / P-B10: GET leave-requests/{id} (manager) never shows the restricted type', function () {
    $leave = lvRequest($this->team['employee'], $this->sick, ['2026-11-10']);
    Sanctum::actingAs($this->team['managerUser']);

    assertNoRestrictedType($this->getJson("/api/v1/leave-requests/{$leave->id}")->assertOk()->getContent(), $this->sick, 'the leave detail');
});

it('H-17 / P-B10: team and employee balances (manager) never show the restricted type', function () {
    lvRequest($this->team['employee'], $this->sick, ['2026-11-10']);
    Sanctum::actingAs($this->team['managerUser']);

    assertNoRestrictedType($this->getJson('/api/v1/leave-balances')->assertOk()->getContent(), $this->sick, 'team balances');
    assertNoRestrictedType($this->getJson("/api/v1/employees/{$this->team['employee']->id}/leave-balances")->assertOk()->getContent(), $this->sick, 'employee balances');
});

it('H-17 guard: the leave calendar (manager) shows "on leave" without the restricted type', function () {
    lvRequest($this->team['employee'], $this->sick, ['2026-11-10']);
    Sanctum::actingAs($this->team['managerUser']);

    assertNoRestrictedType($this->getJson('/api/v1/leave-calendar?from=2026-11-01&to=2026-11-30')->assertOk()->getContent(), $this->sick, 'the leave calendar');
});

it('H-17 guard: the employee and HR still see the restricted type', function () {
    $leave = lvRequest($this->team['employee'], $this->sick, ['2026-11-10']);

    foreach (['user', 'hr'] as $who) {
        Sanctum::actingAs($this->team[$who]);
        expect($this->getJson("/api/v1/leave-requests/{$leave->id}")->assertOk()->json('data.leave_type.id'))->toBe($this->sick->id);
    }
});

it('G-16 / H-13: the department report shows restricted types as plain leave', function () {
    lvRequest($this->team['employee'], $this->sick, ['2026-11-10']);

    $section = app(LeaveSection::class)->compile($this->team['department'], 2026, 11, (string) str()->uuid());
    expect($section['employees'] ?? [])->not->toBeEmpty('setup: the report has no leave rows');
    assertNoRestrictedType(json_encode($section, JSON_UNESCAPED_UNICODE) ?: '', $this->sick, 'the department report');
});

it('H-17: the leave_attachment_missing notification to the manager (approver) never names the restricted type', function () {
    $leave = sickViaApi($this->team, $this->sick);
    Event::dispatch(new LeaveAttachmentMissing($leave->id));

    Sanctum::actingAs($this->team['managerUser']);
    $r = $this->getJson('/api/v1/notifications')->assertOk();
    expect(str_contains($r->getContent(), 'attachment'))->toBeTrue('setup: no attachment notice reached the manager: '.$r->getContent());
    assertNoRestrictedType($r->getContent(), $this->sick, 'the leave_attachment_missing notification');
});

it('P-B09 / H-17: the manager never reads another approver\'s note on a restricted leave', function () {
    $leave = sickViaApi($this->team, $this->sick);
    lvApprove($leave, $this->team['managerUser']);
    $step = $leave->approvalInstance()->firstOrFail()->steps()->where('status', 'pending')->firstOrFail();
    app(ApprovalEngine::class)->approve($step, $this->team['hr'], 'Per hospital report: knee surgery');

    Sanctum::actingAs($this->team['managerUser']);
    $body = $this->getJson("/api/v1/leave-requests/{$leave->id}")->assertOk()->getContent();
    expect(str_contains($body, 'knee surgery'))->toBeFalse('P-B09: the manager reads HR\'s medical note');
});
