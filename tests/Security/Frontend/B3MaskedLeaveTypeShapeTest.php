<?php

declare(strict_types=1);

/*
 * SECURITY SPEC (frontend triage B3-2 / B3-3, owner-approved docs/FRONTEND_REQUESTS_TRIAGE.md; H-17; CLAUDE.md A.18;
 * auditor 2, 2026-11-23). Target: tests/Security/Frontend/. Written from the triage answer only (no worker code):
 *   for a viewer who may not see a restricted (medical) type, EVERY endpoint shows
 *   leave_type: {id: null, code: null, name: "Leave", unit}  (exactly these keys; `unit` a string) — never `null`,
 *   never a different partial shape.
 * Method: as the department head (first-stage approver), walk the JSON of every leave-bearing endpoint and check every
 * value stored under a `leave_type` key: it is an object; when its id is null it is EXACTLY the masked shape. The
 * endpoints that list the subordinate's sick leave must show at least one masked shape (coverage). The employee and HR
 * still see the real type (guard).
 * Tagged: fails today wherever a masked type is null or a different shape.
 */

use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Modules\Identity\Models\User;
use Modules\Leave\Models\LeaveRequest;

require_once dirname(__DIR__, 2).'/Feature/Leave/Support/helpers.php';

function b3Get(User $viewer, string $uri): TestResponse
{
    app('auth')->forgetGuards();
    Sanctum::actingAs($viewer->fresh());

    return test()->withHeaders(['Accept-Language' => 'en'])->getJson($uri);
}

/**
 * Every value under a `leave_type` key in $data, with its JSON path.
 *
 * @return list<array{0: string, 1: mixed}>
 */
function b3LeaveTypes(mixed $data, string $path = '$'): array
{
    $found = [];
    if (is_array($data)) {
        foreach ($data as $k => $v) {
            if ($k === 'leave_type') {
                $found[] = ["{$path}.{$k}", $v];
            }
            array_push($found, ...b3LeaveTypes($v, "{$path}.{$k}"));
        }
    }

    return $found;
}

/** @return array{masked: int, bad: list<string>} */
function b3Check(TestResponse $r, string $where): array
{
    expect($r->status())->toBe(200, "setup: {$where} answered {$r->status()}");
    $masked = 0;
    $bad = [];
    foreach (b3LeaveTypes($r->json()) as [$path, $value]) {
        if (! is_array($value)) {
            $bad[] = "{$where} {$path} = ".json_encode($value).' (expected an object, never null)';

            continue;
        }
        if (! array_key_exists('id', $value) || $value['id'] !== null) {
            continue; // a visible type
        }
        $keys = array_keys($value);
        sort($keys);
        if ($keys !== ['code', 'id', 'name', 'unit'] || $value['code'] !== null || $value['name'] !== 'Leave' || ! is_string($value['unit'])) {
            $bad[] = "{$where} {$path} = ".json_encode($value).' (expected exactly {id: null, code: null, name: "Leave", unit})';

            continue;
        }
        $masked++;
    }

    return ['masked' => $masked, 'bad' => $bad];
}

function b3SickViaApi(User $user, string $day): LeaveRequest
{
    app('auth')->forgetGuards();
    Sanctum::actingAs($user->fresh());
    $r = test()->postJson('/api/v1/leave-requests', ['leave_type_id' => lvType('sick')->id, 'starts_on' => $day, 'ends_on' => $day]);
    expect($r->status())->toBe(201, 'setup: sick leave submission failed: '.$r->getContent());

    return LeaveRequest::query()->findOrFail($r->json('data.id'));
}

beforeEach(function () {
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
    lvSetup();
    $this->travelTo('2026-11-19 10:00:00');
    $this->team = lvTeam();
    expect(lvType('sick')->attachment_restricted)->toBeTrue();
    $this->recorded = lvRequest($this->team['employee'], lvType('sick'), ['2026-11-10']);   // approved (recorded)
    $this->pending = b3SickViaApi($this->team['user'], '2026-11-24');                       // waits at the manager step
    $this->decided = b3SickViaApi($this->team['user'], '2026-11-25');
    lvApprove($this->decided, $this->team['managerUser']);                                   // in the head's decisions
});

it('B3-2: every endpoint a department head opens shows a restricted type exactly as {id: null, code: null, name: "Leave", unit}, never null', function () {
    $head = $this->team['managerUser'];
    $employee = $this->team['employee']->id;
    $mustMask = [ // these list the subordinate's sick leave, so at least one masked shape must appear
        'leave list' => '/api/v1/leave-requests?per_page=100',
        'leave detail' => "/api/v1/leave-requests/{$this->recorded->id}",
        'requests feed (team)' => '/api/v1/requests/feed?scope=team',
    ];
    $shapeOnly = [ // checked wherever a leave_type appears
        'approval inbox' => '/api/v1/approvals/inbox?per_page=100',   // no leave_type today, even for visible types
        'approval decisions' => '/api/v1/approvals/decisions?per_page=100',
        'team balances' => '/api/v1/leave-balances?per_page=100',
        'employee balances' => "/api/v1/employees/{$employee}/leave-balances",
        'balance history' => "/api/v1/employees/{$employee}/leave-balances/history?leave_type_id=".lvType('annual')->id,
        'leave calendar' => '/api/v1/leave-calendar?from=2026-11-01&to=2026-11-30',
    ];
    $bad = [];
    foreach ($mustMask as $where => $uri) {
        $c = b3Check(b3Get($head, $uri), $where);
        array_push($bad, ...$c['bad']);
        if ($c['masked'] === 0) {
            $bad[] = "{$where}: no masked leave_type although it lists the subordinate's sick leave";
        }
    }
    foreach ($shapeOnly as $where => $uri) {
        array_push($bad, ...b3Check(b3Get($head, $uri), $where)['bad']);
    }
    expect($bad)->toBe([], "B3-2: masked leave types with the wrong shape:\n".implode("\n", $bad));
});

it('B3-2 guard: the employee and HR see the real restricted type (never the masked shape)', function () {
    foreach (['user', 'hr'] as $who) {
        $type = b3Get($this->team[$who], "/api/v1/leave-requests/{$this->recorded->id}")->assertOk()->json('data.leave_type');
        expect($type['id'] ?? null)->toBe(lvType('sick')->id, "B3-2: {$who} no longer sees the restricted type");
    }
});

it('B3-2: the request history (employees/{id}/request-history) carries the one shape on leave rows, masked for the head', function () {
    $r = b3Get($this->team['managerUser'], "/api/v1/employees/{$this->team['employee']->id}/request-history");
    expect($r->status())->toBe(200, 'setup: request history answered '.$r->status());
    $bad = [];
    $masked = 0;
    foreach ((array) $r->json('data') as $i => $row) {
        if (! in_array($row['type'] ?? null, ['leave', 'hourly_leave'], true)) {
            continue; // rows that are not leave may carry no leave_type
        }
        $type = $row['leave_type'] ?? 'absent';
        if (! is_array($type)) {
            $bad[] = "row {$i} ({$row['type']}): leave_type = ".json_encode($type).' (expected the one object shape)';

            continue;
        }
        $keys = array_keys($type);
        sort($keys);
        if ($keys !== ['code', 'id', 'name', 'unit']) {
            $bad[] = "row {$i}: leave_type keys ".json_encode($keys);
        } elseif ($type['id'] === null) {
            $masked += ($type['code'] === null && $type['name'] === 'Leave' && is_string($type['unit'])) ? 1 : 0;
        } elseif ($type['id'] === lvType('sick')->id) {
            $bad[] = "row {$i}: the head sees the restricted type";
        }
    }
    if ($masked === 0) {
        $bad[] = 'no masked leave_type on the subordinate\'s sick leave rows';
    }
    expect($bad)->toBe([], "B3-2 (request history):\n".implode("\n", $bad));
});
