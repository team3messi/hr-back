<?php

declare(strict_types=1);

/*
 * SECURITY SPEC (§2 Dashboard; handover §10.1 item (b), security review, 2026-11-22). Target: tests/Security/Dashboard/.
 * Written from the plan and the decided confirmed pin only (not from the implementation): the overdue list is
 * GET /api/v1/approvals/pending?overdue=1 (page-paginated, meta.total), overdue = the pending step's escalate_at < now;
 * a department head sees its subtree's requests, requests.view_all sees all, nobody sees their own requests.
 * The dashboard's `team_overdue_requests` (department head) and `overdue_requests` (HR) are `count` widgets whose
 * `link` is that list (path approvals/pending, overdue=1) and whose value == its meta.total AS THE VIEWER. The head's
 * counter therefore never counts its own overdue request, a request outside its subtree, or a step not yet due.
 * Fails today: GET dashboard / approvals/pending answer 404 (HEAD), or the head has no team_overdue_requests (live tree).
 */

use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Modules\Identity\Models\User;

require_once dirname(__DIR__).'/Exports/ExportsSupport.php';

function dovSubmit(User $user, string $day): string
{
    Sanctum::actingAs($user->fresh());
    $r = test()->postJson('/api/v1/leave-requests', ['leave_type_id' => lvType('annual')->id, 'starts_on' => $day, 'ends_on' => $day, 'reason' => 'dov']);
    expect($r->status())->toBe(201, 'setup: leave submission answered '.$r->status().' '.$r->getContent());

    return (string) $r->json('data.id');
}

function dovDeadline(string $leaveId, string $when): void
{
    $instance = DB::table('approval_instances')->where('subject_id', $leaveId)->value('id');
    expect($instance)->not->toBeNull('setup: no approval instance');
    DB::table('approval_instance_steps')->where('approval_instance_id', $instance)->where('status', 'pending')->update(['escalate_at' => $when]);
}

/** @return array{0: array<string, mixed>, 1: int} the widget and the meta.total of its link, both as the viewer */
function dovWidget(User $viewer, string $key): array
{
    Sanctum::actingAs($viewer->fresh());
    $r = test()->getJson('/api/v1/dashboard');
    expect($r->status())->toBe(200, 'DASH: GET dashboard answered '.$r->status());
    $w = collect((array) $r->json('data.widgets'))->firstWhere('key', $key);
    expect($w)->not->toBeNull("DASH: no {$key} widget")
        ->and($w['kind'])->toBe('count', "DASH: {$key} is not a count widget")
        ->and($w['link'] ?? null)->toBeString("DASH: {$key} has no link");

    $parts = parse_url((string) $w['link']);
    parse_str($parts['query'] ?? '', $query);
    expect($parts['path'] ?? '')->toBe('/api/v1/approvals/pending', "DASH: {$key} links to {$w['link']}, not the overdue list")
        ->and((string) ($query['overdue'] ?? ''))->toBeIn(['1', 'true'], "DASH: {$key}'s link does not narrow to overdue=1");

    Sanctum::actingAs($viewer->fresh());
    $list = test()->getJson((string) $w['link']);
    expect($list->status())->toBe(200, "DASH: the viewer cannot open {$w['link']} ({$list->status()})");
    $total = $list->json('meta.total');
    expect($total)->toBeInt("DASH: {$w['link']} has no meta.total");

    return [$w, (int) $total];
}

beforeEach(function () {
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
    $this->travelTo('2026-11-22 10:00:00');
    $this->x = expWorld();
    $w = $this->x->w;
    $overdue = [
        dovSubmit($w->colleague, '2026-11-23'),  // IT: in the head's subtree
        dovSubmit($w->opsWorker, '2026-11-23'),  // OPS: outside the IT head's subtree
        dovSubmit($w->itManager, '2026-11-24'),  // the IT head's own
    ];
    foreach ($overdue as $id) {
        dovDeadline($id, now()->subDay()->toDateTimeString());
    }
    dovDeadline(dovSubmit($w->employee, '2026-11-25'), now()->addDays(3)->toDateTimeString()); // IT, not yet due
});

it('DASH (overdue link): the head\'s team_overdue_requests links to approvals/pending?overdue=1 and counts only its subtree\'s overdue steps, never its own', function () {
    [$w, $total] = dovWidget($this->x->w->itManager, 'team_overdue_requests');
    expect((int) $w['value'])->toBe($total, "DASH: team_overdue_requests = {$w['value']}, its list has {$total}")
        ->and($total)->toBe(1, 'DASH: the head\'s overdue counter is not exactly the colleague\'s request (own, outside or not-yet-due counted?)');
});

it('DASH (overdue link): HR\'s overdue_requests links to approvals/pending?overdue=1 and equals its total; the not-yet-due step is not counted', function () {
    [$w, $total] = dovWidget($this->x->w->hr, 'overdue_requests');
    expect((int) $w['value'])->toBe($total, "DASH: overdue_requests = {$w['value']}, its list has {$total}")
        ->and($total)->toBe(3, 'DASH: HR\'s overdue counter is not the three overdue requests of others');
});
