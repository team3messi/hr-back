<?php

declare(strict_types=1);

/*
 * SECURITY SPEC (F2 requests feed, F4 attendance range, F5 all-contracts list). From the decisions (docs/DECISIONS.md).
 * F2: GET requests/feed?scope=mine|team|awaiting_me&type=&status=&from=&to= (cursor, meta.next_cursor); rows
 * {type, id, employee:{id,name}, status, submitted_at, leave_type?, abilities}; each row passes its type's isVisibleTo;
 * restricted leave for a viewer who may not see it is {id:null, code:null, name:"Leave", unit} (B3-2); awaiting_me never holds the
 * viewer's own request; filters can't widen the scope; system admin: empty, never 5xx; no counts of hidden rows in meta.
 * F4: GET attendance/department?department_id=&from=&to=&employee_id= (extends the single-date endpoint; max 93 days → 422); DH: subtree (never its own row in team
 * views); HR, CEO, Deputy: all; leave status masked as "leave" for managers / CEO / Deputy.
 * Contract note: a plain employee gets 403 (the matrix lists no employee scope).
 * F5: GET contracts?status=&ends_before=&employment_type= — HR only (contracts.view_all); others 403.
 */

use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Modules\Attendance\Models\AttendanceDay;
use Modules\Attendance\Models\FingerprintCorrection;
use Modules\Employees\Models\Contract;
use Modules\Identity\Enums\Role;
use Modules\Identity\Models\User;
use Modules\Requests\Models\AdministrativeNeed;
use Modules\Store\Models\ItemRequest;

require_once dirname(__DIR__, 2).'/Feature/Leave/Support/helpers.php';

beforeEach(function () {
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
    lvSetup();
    $this->travelTo('2026-11-19 10:00:00');
    $this->t = lvTeam(); // department, manager (+ managerUser), employee (+ user), hr
    $this->other = lvTeam(); // a second, unrelated department
    $this->sick = lvType('sick');
    $this->sickLeave = lvRequest($this->t['employee'], $this->sick, ['2026-11-10']);
    $this->need = AdministrativeNeed::factory()->create(['employee_id' => $this->t['employee']->id]);
    $this->otherLeave = lvRequest($this->other['employee'], lvType('annual'), ['2026-11-11']);
    $this->ownManagerLeave = lvRequest($this->t['manager'], lvType('annual'), ['2026-11-12']);
});

function f2Feed($test, string $query): array
{
    $r = $test->getJson('/api/v1/requests/feed?'.$query);
    expect($r->status())->toBe(200, "F2: feed answered {$r->status()} for ?{$query}");

    return collect((array) $r->json('data'))->pluck('id')->all();
}

it('F2: scope=mine returns exactly the viewer\'s own requests', function () {
    Sanctum::actingAs($this->t['user']);
    $ids = f2Feed($this, 'scope=mine');

    expect($ids)->toContain($this->sickLeave->id)->toContain($this->need->id)
        ->not->toContain($this->otherLeave->id)->not->toContain($this->ownManagerLeave->id);
});

it('F2: scope=team is the managed subtree for a department head (not its own, not other departments); all for HR', function () {
    Sanctum::actingAs($this->t['managerUser']);
    $ids = f2Feed($this, 'scope=team');
    expect($ids)->toContain($this->sickLeave->id)->not->toContain($this->otherLeave->id)->not->toContain($this->ownManagerLeave->id);

    Sanctum::actingAs($this->t['hr']);
    expect(f2Feed($this, 'scope=team'))->toContain($this->sickLeave->id)->toContain($this->otherLeave->id);
});

it('F2: a restricted leave type is masked as "Leave" for the department head, visible to HR and the employee', function () {
    Sanctum::actingAs($this->t['managerUser']);
    $row = collect($this->getJson('/api/v1/requests/feed?scope=team')->assertOk()->json('data'))->firstWhere('id', $this->sickLeave->id);
    // B3-2 (owner, one masked shape everywhere; security review, 2026-11-23): {id: null, code: null, name: "Leave", unit}.
    $type = (array) ($row['leave_type'] ?? []);
    expect(array_keys($type))->toEqualCanonicalizing(['id', 'code', 'name', 'unit'])
        ->and(array_diff_key($type, ['unit' => true]))->toBe(['id' => null, 'code' => null, 'name' => 'Leave'])
        ->and($type['unit'] ?? null)->toBe($this->sick->unit instanceof BackedEnum ? $this->sick->unit->value : $this->sick->unit);

    Sanctum::actingAs($this->t['hr']);
    expect(collect($this->getJson('/api/v1/requests/feed?scope=team')->json('data'))->firstWhere('id', $this->sickLeave->id)['leave_type']['id'] ?? null)->toBe($this->sick->id);
    Sanctum::actingAs($this->t['user']);
    expect(collect($this->getJson('/api/v1/requests/feed?scope=mine')->json('data'))->firstWhere('id', $this->sickLeave->id)['leave_type']['id'] ?? null)->toBe($this->sick->id);
});

it('F2: awaiting_me lists the steps the viewer may decide and never the viewer\'s own request', function () {
    Sanctum::actingAs($this->t['user']);
    $pending = $this->postJson('/api/v1/leave-requests', ['leave_type_id' => lvType('annual')->id, 'starts_on' => '2026-11-25', 'ends_on' => '2026-11-25'])->assertCreated()->json('data.id');
    Sanctum::actingAs($this->t['managerUser']);
    $ownPending = $this->postJson('/api/v1/leave-requests', ['leave_type_id' => lvType('annual')->id, 'starts_on' => '2026-11-26', 'ends_on' => '2026-11-26'])->assertCreated()->json('data.id');

    $ids = f2Feed($this, 'scope=awaiting_me');
    expect($ids)->toContain($pending)->not->toContain($ownPending);
});

it('F2: filters can never widen the scope', function () {
    Sanctum::actingAs($this->t['managerUser']);
    expect(f2Feed($this, "scope=team&employee_id={$this->other['employee']->id}"))->not->toContain($this->otherLeave->id)
        ->and(f2Feed($this, 'scope=team&type=leave_request&status=approved'))->not->toContain($this->otherLeave->id);

    Sanctum::actingAs($this->t['user']); // a plain employee has no team
    $r = $this->getJson('/api/v1/requests/feed?scope=team');
    expect($r->status() === 403 || (int) count((array) $r->json('data')) === 0)->toBeTrue('F2: a plain employee reads a team feed');
});

it('F2: the system admin gets an empty feed, never a 5xx; meta holds no counts of rows', function () {
    $sa = tap(User::factory()->create())->assignRole(Role::SystemAdmin->value);
    Sanctum::actingAs($sa);
    foreach (['mine', 'team', 'awaiting_me'] as $scope) {
        $r = $this->getJson("/api/v1/requests/feed?scope={$scope}");
        expect($r->status())->toBeIn([200, 403])->and($r->status() === 200 ? count((array) $r->json('data')) : 0)->toBe(0);
    }
    Sanctum::actingAs($this->t['managerUser']);
    $meta = (array) $this->getJson('/api/v1/requests/feed?scope=team')->assertOk()->json('meta');
    expect(array_intersect(array_keys($meta), ['total', 'count', 'total_count']))->toBe([]);
});

it('F4: the attendance range (attendance/department) is scoped, capped at 93 days, and masks the leave type', function () {
    AttendanceDay::factory()->create(['employee_id' => $this->t['employee']->id, 'date' => '2026-11-10', 'status' => 'on_leave']);
    AttendanceDay::factory()->create(['employee_id' => $this->other['employee']->id, 'date' => '2026-11-10']);
    $own = $this->t['department']->id;
    $foreign = $this->other['department']->id;

    Sanctum::actingAs($this->t['managerUser']);
    $r = $this->getJson("/api/v1/attendance/department?department_id={$own}&from=2026-11-01&to=2026-11-30")->assertOk();
    $body = (string) json_encode($r->json(), JSON_UNESCAPED_UNICODE);
    expect($body)->toContain($this->t['employee']->id)->not->toContain($this->other['employee']->id);
    expect(str_contains($body, $this->sick->id) || str_contains($body, (string) $this->sick->name_en) || str_contains($body, (string) $this->sick->name_ar))
        ->toBeFalse('F4: the restricted leave type reaches a manager');

    $dept = $this->getJson("/api/v1/attendance/department?department_id={$foreign}&from=2026-11-01&to=2026-11-30");
    expect($dept->status() === 403 || ($dept->status() === 200 && ! str_contains($dept->getContent(), $this->other['employee']->id)))->toBeTrue('F4: a department filter widened the head\'s scope');
    $emp = $this->getJson("/api/v1/attendance/department?department_id={$own}&from=2026-11-01&to=2026-11-30&employee_id={$this->other['employee']->id}");
    expect($emp->status() === 403 || ! str_contains($emp->getContent(), $this->other['employee']->id))->toBeTrue('F4: an employee filter widened the head\'s scope');
    expect($this->getJson("/api/v1/attendance/department?department_id={$own}&from=2026-08-01&to=2026-11-30")->status())->toBe(422, 'F4: more than 93 days accepted');
    $this->getJson("/api/v1/attendance/department?department_id={$own}&date=2026-11-10")->assertOk(); // the single date stays accepted

    Sanctum::actingAs($this->t['hr']);
    expect($this->getJson("/api/v1/attendance/department?department_id={$foreign}&from=2026-11-01&to=2026-11-30")->assertOk()->getContent())->toContain($this->other['employee']->id);

    Sanctum::actingAs($this->t['user']);
    expect($this->getJson("/api/v1/attendance/department?department_id={$own}&from=2026-11-01&to=2026-11-30")->status())->toBe(403);
});

it('F5: the all-contracts list is HR only', function () {
    Contract::factory()->create(['employee_id' => $this->t['employee']->id, 'ends_on' => '2026-12-31']);

    Sanctum::actingAs($this->t['hr']);
    $this->getJson('/api/v1/contracts?status=active&ends_before=2027-01-31&employment_type=fixed_term')->assertOk();
    foreach (['employee' => $this->t['user'], 'head' => $this->t['managerUser']] as $who => $viewer) {
        Sanctum::actingAs($viewer);
        expect($this->getJson('/api/v1/contracts')->status())->toBe(403, "F5: {$who} reads all contracts");
    }
    foreach ([Role::Ceo, Role::DeputyCeo, Role::Storekeeper] as $role) {
        Sanctum::actingAs(userWithRoles([$role]));
        expect($this->getJson('/api/v1/contracts')->status())->toBe(403, "F5: {$role->value} reads all contracts");
    }
});

/*
 * M-9 (owner, DECIDED): the CEO and the Deputy see in the feed only their own requests and what awaits their decision;
 * company-wide fingerprint corrections are NOT in their `team` scope (even though attendance.view_all lets them read
 * attendance).
 */
it('F2 M-9: the CEO and the Deputy never get company-wide fingerprint corrections in their team feed', function () {
    $correction = FingerprintCorrection::factory()->create(['employee_id' => $this->t['employee']->id]);

    foreach ([Role::Ceo, Role::DeputyCeo] as $role) {
        Sanctum::actingAs(userWithRoles([$role]));
        foreach (['team', 'mine', 'awaiting_me'] as $scope) {
            $r = $this->getJson("/api/v1/requests/feed?scope={$scope}");
            expect($r->status())->toBe(200, "F2 M-9: feed answered {$r->status()} for {$role->value} ?scope={$scope}")
                ->and(collect((array) $r->json('data'))->pluck('id')->all())->not->toContain($correction->id);
        }
    }
});

/*
 * F2 team-scope rule (decision, confirmed 2026-11-22): team = the manager's subtree, plus requests.view_all (all types),
 * plus each per-type view_all right for ITS OWN type only (leave.view_all → leave, store.view_all → item requests,
 * attendance.view_all → fingerprint corrections, memos.view_all → memos), EXCEPT M-9 (the CEO / Deputy never get
 * company-wide fingerprint corrections through attendance.view_all).
 */
it('F2 team rule: a per-type view_all right adds only its own type to the team feed', function () {
    $item = ItemRequest::factory()->create(['employee_id' => $this->other['employee']->id]);
    $correction = FingerprintCorrection::factory()->create(['employee_id' => $this->other['employee']->id]);

    Sanctum::actingAs(userWithRoles([Role::Storekeeper])); // store.view_all only
    $ids = f2Feed($this, 'scope=team');
    expect($ids)->toContain($item->id)->not->toContain($this->otherLeave->id)->not->toContain($correction->id);

    $attendanceViewer = userWithRoles();
    $attendanceViewer->givePermissionTo('attendance.view_all'); // not a seat holder
    Sanctum::actingAs($attendanceViewer->fresh());
    $ids = f2Feed($this, 'scope=team');
    expect($ids)->toContain($correction->id)->not->toContain($item->id)->not->toContain($this->otherLeave->id);

    $leaveViewer = userWithRoles();
    $leaveViewer->givePermissionTo('leave.view_all');
    Sanctum::actingAs($leaveViewer->fresh());
    expect(f2Feed($this, 'scope=team'))->toContain($this->otherLeave->id)->not->toContain($item->id)->not->toContain($correction->id);
});

/*
 * M-9 refinement (owner, 2026-11-22): a CEO / Deputy who HEADS a department gets that subtree in the team feed like any
 * head (corrections included); only the company-wide part derived from attendance.view_all is removed.
 */
it('F2 M-9: a CEO heading a department keeps that subtree in the team feed; company-wide corrections stay out', function () {
    $ceo = $this->t['managerUser']->assignRole(Role::Ceo->value)->refresh(); // the CEO heads the first team's department
    $inSubtree = FingerprintCorrection::factory()->create(['employee_id' => $this->t['employee']->id]);
    $outside = FingerprintCorrection::factory()->create(['employee_id' => $this->other['employee']->id]);

    Sanctum::actingAs($ceo);
    $ids = f2Feed($this, 'scope=team');
    expect($ids)->toContain($this->sickLeave->id)->toContain($inSubtree->id)->not->toContain($outside->id);
});
