<?php

declare(strict_types=1);

/*
 * SECURITY SPEC (owner decision, 2026-11-22; decision contract). Target: tests/Security/Workflow/.
 * All THREE pending kinds of a schedule override: a pending create (past dates), a pending edit (`pending_changes`)
 * and a pending deletion.
 * REJECT POST /schedule-overrides/{id}/reject {note (required)}: an approver per mayApprove (another schedules.manage holder,
 * or the CEO / Deputy through their queue), never the requester of that pending part. WITHDRAW POST /schedule-overrides/{id}/withdraw: the
 * requester of their own pending request only. Effects (both): the pending part is discarded:
 * create → DELETED (decision: the audit row override_rejected / override_withdrawn with note + actor is the trace);
 * edit → only the pending fields cleared, the applied version stays;
 * deletion → cancelled, the override stays.
 * Both audited (the system admin sees no free-text note beyond the usual V11 redaction); both in `abilities`
 * (reject / withdraw) and in the exec queue (a rejected / withdrawn item leaves the CEO's queue).
 * Bypasses: the requester cannot reject their own (403); an approver cannot withdraw someone else's (403);
 * nothing pending → 422 for both; reject without a note → 422.
 * Written from the owner decision and the decided endpoint contract, not from any implementation's code.
 */

use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\DB;
use Modules\Calendar\Models\ScheduleAssignment;
use Modules\Calendar\Models\WorkSchedule;
use Modules\Employees\Models\Employee;
use Modules\Identity\Enums\Role;
use Modules\Organization\Models\Department;

require_once dirname(__DIR__, 2).'/Feature/Calendar/helpers.php';

const ORW_NOTE = 'ORW-NOTE-MARKER reason text';

beforeEach(function () {
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
    $this->travelTo('2026-11-22 10:00:00');
    $this->seed(RolesAndPermissionsSeeder::class);
    ScheduleAssignment::factory()->create(['work_schedule_id' => WorkSchedule::factory()->withHours('08:00', '16:00')->create()->id]);
    $this->lenient = WorkSchedule::factory()->withHours('12:00', '13:00')->create();
    $this->department = Department::factory()->create();
    $this->colleague = Employee::factory()->inDepartment($this->department)->create();
    $this->hr1 = userWithRoleList(Role::Hr); // the requester
    $this->hr2 = userWithRoleList(Role::Hr); // an approver
    $this->ceo = userWithRoleList(Role::Ceo);
    $this->sysadmin = userWithRoleList(Role::SystemAdmin);
});

function orwCreatePast($test): string
{
    actingAsUser($test->hr1);

    return (string) $test->postJson('/api/v1/schedule-overrides', [
        'work_schedule_id' => $test->lenient->id, 'name_ar' => 'دوام', 'name_en' => 'Short day', 'starts_on' => '2026-11-15', 'ends_on' => '2026-11-30',
        'applies_to_everyone' => false, 'department_ids' => [$test->department->id],
    ])->assertStatus(202)->json('data.id');
}

/** An applied past override (hr1 requested, hr2 approved). */
function orwApplied($test): string
{
    $id = orwCreatePast($test);
    actingAsUser($test->hr2);
    $test->postJson("/api/v1/schedule-overrides/{$id}/approve")->assertOk();

    return $id;
}

function orwOn($test, string $date): ?string
{
    actingAsUser($test->hr2);

    return $test->getJson("/api/v1/employees/{$test->colleague->id}/schedule?date={$date}")->assertOk()->json('data.override.id');
}

/** The override's row in GET /schedule-overrides as $user sees it (there is no show route), or null. */
function orwRow($test, $user, string $id): ?array
{
    actingAsUser($user);
    $row = collect((array) $test->getJson('/api/v1/schedule-overrides?per_page=100')->assertOk()->json('data'))->firstWhere('id', $id);

    return is_array($row) ? $row : null;
}

/** Puts $id in the pending state of $kind (by hr1) and returns the override id. */
function orwPending($test, string $kind): string
{
    if ($kind === 'create') {
        return orwCreatePast($test);
    }
    $id = orwApplied($test);
    actingAsUser($test->hr1);
    if ($kind === 'edit') {
        $test->patchJson("/api/v1/schedule-overrides/{$id}", ['starts_on' => '2026-11-25'])->assertStatus(202);
    } else {
        expect($test->deleteJson("/api/v1/schedule-overrides/{$id}")->status())->toBe(202);
    }

    return $id;
}

/** The pending part is gone and the effect matches the kind. */
function orwAssertDiscarded($test, string $kind, string $id): void
{
    if ($kind === 'create') {
        // Decided: a rejected / withdrawn pending create is DELETED; the audit row is the trace.
        expect(orwOn($test, '2026-11-16'))->toBeNull('a discarded pending create was applied');
        expect(DB::table('schedule_overrides')->where('id', $id)->exists())->toBeFalse('a discarded pending create still exists');
        expect(DB::table('audit_logs')->where('subject_id', $id)->exists())->toBeTrue('no audit trace of the discarded create');
        expect(orwRow($test, $test->hr2, $id))->toBeNull('a discarded create is still listed');
        actingAsUser($test->hr2);
        expect($test->postJson("/api/v1/schedule-overrides/{$id}/approve")->status())->toBe(404, 'a discarded create can still be approved');

        return;
    }
    expect(orwOn($test, '2026-11-16'))->toBe($id, "after a discarded {$kind}, the applied override no longer covers its past dates");
    $row = orwRow($test, $test->hr2, $id);
    expect($row)->not->toBeNull()
        ->and($row['changes_pending'] ?? null)->toBeFalse()
        ->and($row['deletion_pending'] ?? null)->toBeFalse()
        ->and($row['pending_changes'] ?? null)->toBeNull()
        ->and($row['starts_on'] ?? null)->toBe('2026-11-15');
    actingAsUser($test->hr2);
    expect($test->postJson("/api/v1/schedule-overrides/{$id}/approve")->status())->toBe(422, 'nothing pending, yet approve did not answer 422');
}

dataset('orw_kinds', ['create', 'edit', 'deletion']);

it('override reject: another approver rejects any pending kind with a note; the pending part is discarded', function (string $kind) {
    $id = orwPending($this, $kind);

    actingAsUser($this->hr2);
    $this->postJson("/api/v1/schedule-overrides/{$id}/reject", [])->assertStatus(422); // note required
    $this->postJson("/api/v1/schedule-overrides/{$id}/reject", ['note' => ORW_NOTE])->assertOk();

    orwAssertDiscarded($this, $kind, $id);
})->with('orw_kinds');

it('override withdraw: the requester withdraws their own pending request of any kind; the pending part is discarded', function (string $kind) {
    $id = orwPending($this, $kind);

    actingAsUser($this->hr1);
    $this->postJson("/api/v1/schedule-overrides/{$id}/withdraw")->assertOk();

    orwAssertDiscarded($this, $kind, $id);
})->with('orw_kinds');

it('override reject: the CEO rejects through the queue, and the item leaves the queue', function (string $kind) {
    $id = orwPending($this, $kind);

    actingAsUser($this->ceo);
    expect(collect((array) $this->getJson('/api/v1/schedule-overrides')->assertOk()->json('data'))->pluck('id')->all())->toContain($id);
    $this->postJson("/api/v1/schedule-overrides/{$id}/reject", ['note' => ORW_NOTE])->assertOk();
    expect(collect((array) $this->getJson('/api/v1/schedule-overrides')->assertOk()->json('data'))->pluck('id')->all())->not->toContain($id);

    orwAssertDiscarded($this, $kind, $id);
})->with('orw_kinds');

it('BYPASS override reject/withdraw: the requester cannot reject their own; an approver cannot withdraw someone else\'s', function (string $kind) {
    $id = orwPending($this, $kind);

    actingAsUser($this->hr1);
    $this->postJson("/api/v1/schedule-overrides/{$id}/reject", ['note' => ORW_NOTE])->assertForbidden();
    actingAsUser($this->hr2);
    $this->postJson("/api/v1/schedule-overrides/{$id}/withdraw")->assertForbidden();
    actingAsUser($this->ceo);
    $this->postJson("/api/v1/schedule-overrides/{$id}/withdraw")->assertForbidden();

    // still pending: another approver can approve it
    actingAsUser($this->hr2);
    $this->postJson("/api/v1/schedule-overrides/{$id}/approve")->assertOk();
})->with('orw_kinds');

it('BYPASS override reject/withdraw: nothing pending → 422 for both', function () {
    $id = orwApplied($this);

    actingAsUser($this->hr2);
    $this->postJson("/api/v1/schedule-overrides/{$id}/reject", ['note' => ORW_NOTE])->assertStatus(422);
    actingAsUser($this->hr1);
    $this->postJson("/api/v1/schedule-overrides/{$id}/withdraw")->assertStatus(422);
    expect(orwOn($this, '2026-11-16'))->toBe($id);
});

it('override reject/withdraw: abilities.reject / abilities.withdraw match who may do it', function (string $kind) {
    $id = orwPending($this, $kind);

    $flags = fn ($user): array => (array) (orwRow($this, $user, $id)['abilities'] ?? []);
    $requester = $flags($this->hr1);
    $approver = $flags($this->hr2);
    expect($requester['reject'] ?? null)->toBeFalse()
        ->and($requester['withdraw'] ?? null)->toBeTrue()
        ->and($approver['reject'] ?? null)->toBeTrue()
        ->and($approver['withdraw'] ?? null)->toBeFalse();

    $applied = orwApplied($this);
    $none = (array) (orwRow($this, $this->hr2, $applied)['abilities'] ?? []);
    expect($none['reject'] ?? null)->toBeFalse()->and($none['withdraw'] ?? null)->toBeFalse();
})->with('orw_kinds');

it('override reject/withdraw: both are audited; the system admin never reads the note text', function () {
    $rejected = orwPending($this, 'edit');
    $before = DB::table('audit_logs')->where('subject_id', $rejected)->count();
    actingAsUser($this->hr2);
    $this->postJson("/api/v1/schedule-overrides/{$rejected}/reject", ['note' => ORW_NOTE])->assertOk();
    expect(DB::table('audit_logs')->where('subject_id', $rejected)->count())->toBeGreaterThan($before, 'the reject was not audited');

    $withdrawn = orwPending($this, 'deletion');
    $before = DB::table('audit_logs')->where('subject_id', $withdrawn)->count();
    actingAsUser($this->hr1);
    $this->postJson("/api/v1/schedule-overrides/{$withdrawn}/withdraw")->assertOk();
    expect(DB::table('audit_logs')->where('subject_id', $withdrawn)->count())->toBeGreaterThan($before, 'the withdraw was not audited');

    actingAsUser($this->sysadmin);
    $body = (string) $this->getJson("/api/v1/audit-logs?subject_id={$rejected}&per_page=100")->assertOk()->getContent();
    expect($body)->not->toContain('ORW-NOTE-MARKER', 'the system admin reads the reject note in the audit log');
});

it('BYPASS override reject/withdraw ordering: someone with no right in any state learns nothing about the pending state', function () {
    // The colleague sees the applied override's id in their own schedule; whether a deletion of it is pending must not
    // show through the reject / withdraw answers (M-1 style: the same refusal whatever the state).
    $applied = orwApplied($this);
    $pending = orwPending($this, 'deletion');
    $outsider = userWithRoleList(); // a plain employee
    actingAsUser($outsider);
    $answers = [];
    foreach ([$applied, $pending] as $id) {
        $answers[] = $this->postJson("/api/v1/schedule-overrides/{$id}/reject", ['note' => ORW_NOTE])->status();
        $answers[] = $this->postJson("/api/v1/schedule-overrides/{$id}/withdraw")->status();
    }
    expect($answers)->toBe([403, 403, 403, 403], 'BYPASS: the answers reveal which override has a pending part: '.json_encode($answers));
});
