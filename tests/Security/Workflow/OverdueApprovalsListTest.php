<?php

declare(strict_types=1);

/*
 * SECURITY SPEC (decision item 4, 2026-11-22). Target: tests/Security/Workflow/.
 * PROPOSED CONTRACT (security review; the project confirms the path): GET /api/v1/approvals/pending — a PAGE-paginated list
 * (meta.total) of pending approval steps; `overdue=1` keeps only steps past their deadline (the step's escalate_at is
 * in the past; a step without a deadline is never overdue). Rows name the request (request_type + subject id).
 * Scope: a department head sees the steps of requests made by employees of its managed subtree; `requests.view_all`
 * (HR) sees all; NOBODY sees their own requests; an account with neither → 403. No restricted leave type (id, name)
 * or leave reason for a manager (HR, holding leave.view_all, may see it). The dashboard's team_overdue_requests /
 * overdue_requests link here once built.
 */

use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Modules\Identity\Models\User;

require_once dirname(__DIR__).'/Exports/ExportsSupport.php';

const OVD_REASON = 'OVDREASONMARK private';

/** Submits a sick leave as $user through the API (the engine creates the steps); returns its id. */
function ovdSubmit(User $user, string $day): string
{
    Sanctum::actingAs($user->fresh());
    $r = test()->postJson('/api/v1/leave-requests', ['leave_type_id' => lvType('sick')->id, 'starts_on' => $day, 'ends_on' => $day, 'reason' => OVD_REASON]);
    expect($r->status())->toBe(201, 'setup: leave submission answered '.$r->status().' '.$r->getContent());

    return (string) $r->json('data.id');
}

/** Sets the deadline of the pending step(s) of a leave request. */
function ovdDeadline(string $leaveId, string $when): void
{
    $instance = DB::table('approval_instances')->where('subject_id', $leaveId)->value('id');
    expect($instance)->not->toBeNull('setup: no approval instance');
    DB::table('approval_instance_steps')->where('approval_instance_id', $instance)->where('status', 'pending')->update(['escalate_at' => $when]);
}

function ovdList(User $viewer, array $query = ['overdue' => 1]): TestResponse
{
    Sanctum::actingAs($viewer->fresh());

    return test()->getJson('/api/v1/approvals/pending?'.http_build_query([...$query, 'per_page' => 100]));
}

beforeEach(function () {
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
    $this->travelTo('2026-11-22 10:00:00');
    $this->x = expWorld();
    $this->w = $this->x->w;
    $this->itLeave = ovdSubmit($this->w->colleague, '2026-11-23');   // IT employee
    $this->opsLeave = ovdSubmit($this->w->opsWorker, '2026-11-23');  // OPS: outside GM
    $this->headOwn = ovdSubmit($this->w->itManager, '2026-11-24');   // the IT head's own
    $this->hrOwn = ovdSubmit($this->w->admin, '2026-11-24');         // an HR member's own
    $this->fresh = ovdSubmit($this->w->employee, '2026-11-25');      // IT, not overdue
    foreach ([$this->itLeave, $this->opsLeave, $this->headOwn, $this->hrOwn] as $id) {
        ovdDeadline($id, now()->subDay()->toDateTimeString());
    }
    ovdDeadline($this->fresh, now()->addDays(3)->toDateTimeString());
});

it('OVERDUE: a department head sees its subtree\'s overdue steps only, never its own request; meta.total counts them', function () {
    $r = ovdList($this->w->itManager);
    expect($r->status())->toBe(200, 'OVERDUE: GET approvals/pending answered '.$r->status());
    $body = (string) $r->getContent();
    expect($body)->toContain($this->itLeave)
        ->not->toContain($this->opsLeave)
        ->not->toContain($this->headOwn)
        ->not->toContain($this->fresh);
    expect($r->json('meta.total'))->toBe(count((array) $r->json('data')));

    $gm = (string) ovdList($this->w->gmManager)->assertOk()->getContent();
    expect($gm)->toContain($this->itLeave)->toContain($this->headOwn)->not->toContain($this->opsLeave);
});

it('OVERDUE: HR (requests.view_all) sees every overdue step except its own requests', function () {
    $hr = (string) ovdList($this->w->admin)->assertOk()->getContent();
    expect($hr)->toContain($this->itLeave)->toContain($this->opsLeave)->toContain($this->headOwn)
        ->not->toContain($this->hrOwn)->not->toContain($this->fresh);
    // V44: an HR member's own request is approved at once, so it is overdue for nobody, the other HR member included.
    expect((string) ovdList($this->w->hr)->assertOk()->getContent())->not->toContain($this->hrOwn);
});

it('OVERDUE: without overdue=1 the not-yet-due step is listed too; overdue=1 only narrows', function () {
    $all = (string) ovdList($this->w->itManager, [])->assertOk()->getContent();
    expect($all)->toContain($this->fresh)->toContain($this->itLeave)->not->toContain($this->opsLeave);
});

it('OVERDUE: no restricted leave type or leave reason for a manager', function () {
    $sick = lvType('sick');
    foreach (['itManager', 'gmManager'] as $who) {
        $body = (string) ovdList($this->w->{$who})->assertOk()->getContent();
        foreach ([$sick->id, (string) $sick->name_ar, (string) $sick->name_en, OVD_REASON] as $needle) {
            expect(str_contains($body, $needle))->toBeFalse("OVERDUE: {$who} sees a restricted leave detail ({$needle})");
        }
    }
});

it('OVERDUE: an account with no team and no requests.view_all gets 403', function () {
    foreach (['opsWorker', 'sysadmin'] as $who) {
        expect(ovdList($this->w->{$who})->status())->toBe(403, "OVERDUE: {$who} opened the overdue list");
    }
});
