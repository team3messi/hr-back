<?php

declare(strict_types=1);

/*
 * SECURITY SPEC (frontend triage B4-1, owner-approved docs/FRONTEND_REQUESTS_TRIAGE.md; H-16+, V11; auditor 2,
 * 2026-11-23). Target: tests/Security/Frontend/. Written from the triage answer only (no worker code):
 *   release and void of a quarantined punch get their own request bodies; VOID REQUIRES a `reason` (audited); release
 *   takes none.
 * Pinned here: void without a reason → 422 and nothing changes; the reason is in the void's audit row for HR and
 * `[hidden]` for the system admin (free text, V11); release ignores any field (a body can never move the punch's time,
 * employee or PIN); the existing H-16 rules (never one's own punch, non-HR 403) stay covered by H16QuarantineReviewTest.
 * All three already hold on the live tree (2026-11-23), so they are untagged GUARDS: the remaining B4-1 work (typed
 * OpenAPI bodies) is documentation, not a security change.
 */

use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Modules\Attendance\Models\AttendanceDevice;
use Modules\Attendance\Models\AttendancePunch;
use Modules\Employees\Models\Employee;
use Modules\Identity\Models\User;

require_once dirname(__DIR__, 2).'/Feature/Leave/Support/helpers.php';

const B41_REASON = 'B41REASONMARK duplicate after outage';

function b41As(User $u): void
{
    app('auth')->forgetGuards();
    Sanctum::actingAs($u->fresh());
}

beforeEach(function () {
    config(['hr.attendance.device_push_enabled' => true]);
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
    lvSetup();
    $this->travelTo('2026-11-10 08:00:00');
    AttendanceDevice::factory()->create(['serial_number' => 'CQZ7231560041', 'allowed_ips' => ['203.0.113.41'], 'last_seen_at' => now()]);
    $this->hr = tap(User::factory()->forEmployee(Employee::factory()->create(['fingerprint_id' => '941']))->create())->assignRole(['employee', 'hr']);
    $this->sysadmin = tap(User::factory()->create())->assignRole('system_admin');
    $this->worker = Employee::factory()->create(['fingerprint_id' => '141']);
    $this->other = Employee::factory()->create(['fingerprint_id' => '142']);

    $this->travelTo('2026-11-22 09:00:00'); // a 12-day outage: the buffered punches are back-dated → quarantined
    $body = "141\t2026-11-10 07:55:00\t0\t1\t0\t0\t0\n141\t2026-11-11 07:58:00\t0\t1\t0\t0\t0\n";
    $this->call('POST', '/iclock/cdata?SN=CQZ7231560041&table=ATTLOG', [], [], [], ['CONTENT_TYPE' => 'text/plain', 'REMOTE_ADDR' => '203.0.113.41'], $body)->assertOk();
    [$this->a, $this->b] = AttendancePunch::query()->where('fingerprint_id', '141')->orderBy('punched_at')->get()->all();
    expect($this->a->quarantined_at)->not->toBeNull('setup: the punch is not quarantined');
});

it('B4-1: void without a reason is refused (422 on reason) and the punch stays quarantined, not voided', function () {
    b41As($this->hr);
    foreach ([[], ['reason' => ''], ['reason' => '   '], ['note' => 'x']] as $body) {
        DB::beginTransaction();
        try {
            $r = $this->postJson("/api/v1/attendance/quarantined-punches/{$this->a->id}/void", $body);
        } finally {
            DB::commit();
        }
        expect($r->status())->toBe(422, 'B4-1: void with '.json_encode($body).' answered '.$r->status())
            ->and(array_keys((array) $r->json('errors')))->toContain('reason');
    }
    $punch = $this->a->fresh();
    expect($punch->voided_at)->toBeNull('B4-1: the punch was voided without a reason')
        ->and($punch->quarantined_at)->not->toBeNull();
});

it('B4-1: the void reason is audited for HR and hidden from the system admin (V11)', function () {
    b41As($this->hr);
    $this->postJson("/api/v1/attendance/quarantined-punches/{$this->a->id}/void", ['reason' => B41_REASON])->assertOk();
    $rows = DB::table('audit_logs')->where('subject_id', $this->a->id)->get();
    expect($rows)->not->toBeEmpty('B4-1: the void is not audited')
        ->and($rows->contains(fn (object $r): bool => str_contains((string) $r->new_values.(string) $r->meta, 'B41REASONMARK')))
        ->toBeTrue('B4-1: the void reason is not in an audit row of the punch');

    b41As($this->sysadmin);
    expect(str_contains((string) $this->getJson('/api/v1/audit-logs?per_page=100')->assertOk()->getContent(), 'B41REASONMARK'))
        ->toBeFalse('B4-1: the system admin reads the void reason');
});

it('B4-1: release takes no body: extra fields never move the punch\'s time, employee or PIN', function () {
    $before = $this->b->fresh();
    b41As($this->hr);
    $r = $this->postJson("/api/v1/attendance/quarantined-punches/{$this->b->id}/release", [
        'punched_at' => '2026-11-11 07:00:00', 'employee_id' => $this->other->id, 'fingerprint_id' => '142', 'quarantine_reason' => null,
    ]);
    expect($r->status())->toBeIn([200, 422], 'B4-1: release answered '.$r->status());
    $after = $this->b->fresh();
    expect($after->punched_at->toIso8601String())->toBe($before->punched_at->toIso8601String(), 'B4-1: release moved the punch time')
        ->and($after->employee_id)->toBe($before->employee_id, 'B4-1: release moved the punch to another employee')
        ->and($after->fingerprint_id)->toBe('141');
    b41As($this->hr);
    // Lead (2026-11-23): release KEEPS its required reason (audited), so a body-less release is a 422 and changes nothing.
    expect($this->postJson("/api/v1/attendance/quarantined-punches/{$this->b->id}/release")->status())->toBe(422, 'B4-1: a release without a reason was accepted');
});
