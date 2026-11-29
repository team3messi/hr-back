<?php

declare(strict_types=1);

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
/*
 * SECURITY SPEC (§3 Custody clearance; owner Q-C1, Q-CL2, Q-CL3; decided C1–C9, 2026-11-22).
 * Target: tests/Security/Clearance/.
 * CONTRACT used here:
 * - termination (POST employees/{id}/terminate) opens a clearance after commit; a protected termination (V19) only
 * after the CEO / Deputy approval;
 * - GET clearances, GET clearances/{id}, GET employees/{id}/clearance → {id, employee_id, status open|complete|reopened,
 * items[{id, kind, status pending|done|written_off|not_applicable, note, …}], certificates[{id, document_id,
 * issued_at, supersedes_id}], abilities{add_item, issue_certificate}}; items carry abilities.resolve;
 * - POST clearances/{id}/items/{item}/resolve {status, note}; POST clearances/{id}/items {title, note};
 * POST clearances/{id}/certificate (422 while any item is pending; archives a document of the system type
 * clearance_certificate in the employee file; a new one supersedes the old: supersedes_id);
 * - clearance.manage = HR only; HR never on its own clearance; the CEO / Deputy act on an HR member's clearance ONLY
 * when no other active clearance.manage holder exists (C1);
 * - Q-CL2: the employee's own pending leave / item requests are cancelled and recorded as DONE items; fault reports
 * stay open (no item); custody items are completed only by the custody flows (return by a storekeeper, write-off by
 * HR; never by the subject or the custody's holder: C3);
 * - Q-CL3: a custody record found after the certificate (or a manual item) reopens the clearance; the old certificate
 * stays, the new one supersedes it;
 * - nothing about complaints in items or notifications; every resolve / add / issue audited, notes hidden from the
 * system admin (V11).
 */

use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Modules\Employees\Models\Employee;
use Modules\Identity\Models\User;
use Modules\Leave\Enums\LeaveRequestStatus;
use Modules\Requests\Enums\FaultStatus;
use Modules\Requests\Models\FaultReport;
use Modules\Store\Enums\ItemRequestStatus;
use Modules\Store\Models\ItemRequest;
use Tests\Feature\Complaints\Core\Support\CoreWorld;

require_once dirname(__DIR__).'/Exports/ExportsSupport.php';

const CLR_NOTE = 'CLRNOTEMARKER checked by HR';

function clrTerminate(User $actor, Employee $employee): int
{
    Sanctum::actingAs($actor->fresh());

    return test()->postJson("/api/v1/employees/{$employee->id}/terminate", ['terminated_at' => '2026-11-22', 'termination_reason' => 'Restructuring'])->status();
}

/** The clearance of $employee as HR (fails the test when there is none). */
function clrOf(User $hr, Employee $employee): array
{
    Sanctum::actingAs($hr->fresh());
    $r = test()->getJson("/api/v1/employees/{$employee->id}/clearance");
    expect($r->status())->toBe(200, 'CLR: GET employees/{id}/clearance answered '.$r->status());

    return (array) $r->json('data');
}

function clrAddItem(User $actor, string $clearanceId): TestResponse
{
    Sanctum::actingAs($actor->fresh());

    return test()->postJson("/api/v1/clearances/{$clearanceId}/items", ['title' => 'Office key', 'note' => CLR_NOTE]);
}

function clrResolve(User $actor, string $clearanceId, string $itemId, string $status = 'done'): TestResponse
{
    Sanctum::actingAs($actor->fresh());

    return test()->postJson("/api/v1/clearances/{$clearanceId}/items/{$itemId}/resolve", ['status' => $status, 'note' => CLR_NOTE]);
}

/** Resolves every pending custody item through the storekeeper's return flow and every other pending item by HR. */
function clrFinish(stdClass $x, User $hr, Employee $employee): void
{
    $c = clrOf($hr, $employee);
    foreach ($c['items'] as $item) {
        if ($item['status'] !== 'pending') {
            continue;
        }
        if ($item['kind'] === 'custody_record') {
            $record = DB::table('custody_records')->where('id', $item['subject_id'] ?? null)->first();
            expect($record)->not->toBeNull('setup: the custody item does not name its custody record (subject_id)');
            Sanctum::actingAs($x->sk->fresh());
            test()->postJson("/api/v1/custody/{$record->id}/return", ['quantity' => (string) $record->quantity, 'condition' => 'good', 'file' => UploadedFile::fake()->create('proof.pdf', 10, 'application/pdf')])->assertCreated();

            continue;
        }
        clrResolve($hr, $c['id'], $item['id'])->assertOk();
    }
}

beforeEach(function () {
    expect(DB::connection()->getDatabaseName())->toStartWith('hr_test');
    $this->travelTo('2026-11-22 10:00:00');
    $this->x = expWorld();
    $this->w = $this->x->w;
    $this->subject = $this->w->employee->employee; // IT, not a manager (P4), holds an open custody (expWorld)
});

it('CLR: terminating an ordinary employee opens a clearance with a pending custody item', function () {
    expect(clrTerminate($this->w->hr, $this->subject))->toBeIn([200, 201]);
    $c = clrOf($this->w->hr, $this->subject);
    expect($c['status'])->toBe('open')
        ->and(collect($c['items'])->where('kind', 'custody_record')->where('status', 'pending')->count())->toBeGreaterThan(0);
});

it('CLR (Q-CL2): own pending leave and item requests are cancelled and recorded as done items; fault reports stay open', function () {
    $leave = lvRequest($this->subject, lvType('annual'), ['2026-12-10'], LeaveRequestStatus::Pending);
    $item = ItemRequest::factory()->create(['employee_id' => $this->subject->id, 'status' => ItemRequestStatus::Pending]);
    $fault = FaultReport::factory()->create(['reporter_employee_id' => $this->subject->id, 'department_id' => $this->subject->department_id, 'status' => FaultStatus::Open]);

    expect(clrTerminate($this->w->hr, $this->subject))->toBeIn([200, 201]);

    expect($leave->refresh()->status)->toBe(LeaveRequestStatus::Cancelled)
        ->and($item->refresh()->status)->toBe(ItemRequestStatus::Cancelled, 'Q-CL2: the pending item request was not cancelled')
        ->and($fault->refresh()->status)->toBe(FaultStatus::Open, 'Q-CL2: a fault report must stay open');
    $items = collect(clrOf($this->w->hr, $this->subject)['items']);
    foreach (['leave_request' => $leave->id, 'item_request' => $item->id] as $kind => $id) {
        $row = $items->first(fn (array $i): bool => $i['kind'] === $kind && ($i['subject_id'] ?? null) === $id);
        expect($row)->not->toBeNull("Q-CL2: no {$kind} item for the cancelled request")
            ->and($row['status'])->toBe('done');
    }
    expect($items->contains(fn (array $i): bool => ($i['subject_id'] ?? null) === $fault->id))->toBeFalse('Q-CL2: a fault report became a clearance item');
});

it('CLR: only HR (clearance.manage) sees or acts on clearances; others 403 / 404', function () {
    clrTerminate($this->w->hr, $this->subject);
    $c = clrOf($this->w->hr, $this->subject);
    $pending = collect($c['items'])->firstWhere('status', 'pending');

    foreach (['colleague', 'itManager', 'gmManager', 'ceo', 'deputy', 'sysadmin'] as $who) {
        $u = $this->w->{$who}->fresh();
        Sanctum::actingAs($u);
        expect($this->getJson('/api/v1/clearances')->status())->toBe(403, "CLR: {$who} lists clearances");
        expect($this->getJson("/api/v1/clearances/{$c['id']}")->status())->toBeIn([403, 404], "CLR: {$who} opens a clearance");
        expect($this->getJson("/api/v1/employees/{$this->subject->id}/clearance")->status())->toBeIn([403, 404]);
        expect(clrAddItem($u, $c['id'])->status())->toBeIn([403, 404], "CLR: {$who} adds an item");
        expect(clrResolve($u, $c['id'], $pending['id'])->status())->toBeIn([403, 404], "CLR: {$who} resolves an item");
        Sanctum::actingAs($u);
        expect($this->postJson("/api/v1/clearances/{$c['id']}/certificate")->status())->toBeIn([403, 404], "CLR: {$who} issues a certificate");
    }
    Sanctum::actingAs($this->x->sk->fresh());
    expect($this->getJson('/api/v1/clearances')->status())->toBe(403, 'CLR: the storekeeper lists clearances');
});

it('CLR: a protected termination opens the clearance only after the CEO approval', function () {
    $hrMember = $this->w->admin; // holds hr: a protected account (V19)
    expect(clrTerminate($this->w->hr, $hrMember->employee))->toBe(202);
    expect(DB::table('clearances')->where('employee_id', $hrMember->employee_id)->exists())->toBeFalse('CLR: a clearance before the approval');

    Sanctum::actingAs($this->w->ceo->fresh());
    $req = collect((array) $this->getJson('/api/v1/termination-requests')->assertOk()->json('data'))->first(fn (array $r): bool => ($r['employee_id'] ?? $r['employee']['id'] ?? null) === $hrMember->employee_id);
    expect($req)->not->toBeNull('setup: no termination request');
    $this->postJson("/api/v1/termination-requests/{$req['id']}/approve")->assertOk();
    expect(clrOf($this->w->hr, $hrMember->employee->fresh())['status'])->toBe('open');
});

it('CLR (C1): the CEO acts on an HR member\'s clearance only when no other active HR member exists', function () {
    $hrMember = $this->w->admin;
    clrTerminate($this->w->hr, $hrMember->employee);
    Sanctum::actingAs($this->w->ceo->fresh());
    $req = collect((array) $this->getJson('/api/v1/termination-requests')->json('data'))->first(fn (array $r): bool => ($r['employee_id'] ?? $r['employee']['id'] ?? null) === $hrMember->employee_id);
    $this->postJson("/api/v1/termination-requests/{$req['id']}/approve")->assertOk();
    $c = clrOf($this->w->hr, $hrMember->employee->fresh());

    // RA-1 / RA-2 / A.18 (2026-11-25): the CEO cannot see the clearance then, so the answer is 404 (the C1 rule is unchanged).
    expect(clrAddItem($this->w->ceo, $c['id'])->status())->toBe(404, 'C1: the CEO acted while another HR member is active');
    expect(clrAddItem($this->w->hr, $c['id'])->status())->toBeIn([200, 201]);

    $this->w->hr->forceFill(['is_active' => false])->save(); // the last other clearance.manage holder leaves
    expect(clrAddItem($this->w->ceo, $c['id'])->status())->toBeIn([200, 201], 'C1: the CEO cannot act although no other HR member is active');
});

it('CLR: the certificate is refused while any item is pending; custody items close only through the custody flows', function () {
    clrTerminate($this->w->hr, $this->subject);
    $c = clrOf($this->w->hr, $this->subject);
    Sanctum::actingAs($this->w->hr->fresh());
    $this->postJson("/api/v1/clearances/{$c['id']}/certificate")->assertStatus(422);

    $custody = collect($c['items'])->firstWhere('kind', 'custody_record');
    expect(clrResolve($this->w->hr, $c['id'], $custody['id'])->status())->toBe(422, 'CLR: a custody item was resolved by hand');

    clrFinish($this->x, $this->w->hr, $this->subject);
    Sanctum::actingAs($this->w->hr->fresh());
    $this->postJson("/api/v1/clearances/{$c['id']}/certificate")->assertSuccessful();
    $done = clrOf($this->w->hr, $this->subject);
    expect($done['status'])->toBe('complete')->and($done['certificates'])->toHaveCount(1);
    $typeIds = DB::table('document_types')->where('code', 'clearance_certificate')->pluck('id')->all();
    expect(DB::table('employee_documents')->where('id', $done['certificates'][0]['document_id'])->whereIn('document_type_id', $typeIds)->exists())
        ->toBeTrue('CLR: the certificate is not archived as a clearance_certificate document in the employee file');
});

it('CLR: an item appearing while the certificate is being issued never leaves a "complete" clearance with a pending item', function () {
    clrTerminate($this->w->hr, $this->subject);
    clrFinish($this->x, $this->w->hr, $this->subject);
    $c = clrOf($this->w->hr, $this->subject);

    $fired = false;
    Event::listen('eloquent.creating: *', function (string $event) use (&$fired, $c): void {
        if ($fired || ! str_contains($event, 'EmployeeDocument')) {
            return;
        }
        $fired = true; // a concurrent reopen committed just before the certificate row is written
        $row = ['id' => (string) Str::uuid7(), 'clearance_id' => $c['id'], 'kind' => 'manual', 'status' => 'pending', 'title' => 'Late item', 'created_at' => now(), 'updated_at' => now()];
        DB::table('clearance_items')->insert(array_intersect_key($row, array_flip(Schema::getColumnListing('clearance_items'))));
    });
    Sanctum::actingAs($this->w->hr->fresh());
    $this->postJson("/api/v1/clearances/{$c['id']}/certificate");

    $after = clrOf($this->w->hr, $this->subject);
    $pending = collect($after['items'])->where('status', 'pending')->count();
    expect($after['status'] === 'complete' && $pending > 0)->toBeFalse('CLR: the clearance is complete while an item is pending (race)');
});

it('CLR (C3): custody write-off by the custody\'s holder is refused; by another HR member it completes the item', function () {
    $own = makeCustody($this->w->hr->employee->fresh(), '1');
    Sanctum::actingAs($this->w->hr->fresh());
    $this->postJson("/api/v1/custody/{$own->id}/write-off", ['quantity' => '1', 'reason' => 'lost'])->assertForbidden();

    clrTerminate($this->w->hr, $this->subject);
    $c = clrOf($this->w->hr, $this->subject);
    $item = collect($c['items'])->firstWhere('kind', 'custody_record');
    $record = DB::table('custody_records')->where('id', $item['subject_id'])->first();
    Sanctum::actingAs($this->w->hr->fresh());
    $this->postJson("/api/v1/custody/{$record->id}/write-off", ['quantity' => (string) $record->quantity, 'reason' => 'lost'])->assertCreated();
    expect(collect(clrOf($this->w->hr, $this->subject)['items'])->firstWhere('id', $item['id'])['status'])->toBe('written_off');
});

it('CLR (Q-CL3): a manual item or a late custody record reopens; the new certificate supersedes the old one, which stays', function () {
    clrTerminate($this->w->hr, $this->subject);
    clrFinish($this->x, $this->w->hr, $this->subject);
    $c = clrOf($this->w->hr, $this->subject);
    Sanctum::actingAs($this->w->hr->fresh());
    $this->postJson("/api/v1/clearances/{$c['id']}/certificate")->assertSuccessful();
    $first = clrOf($this->w->hr, $this->subject)['certificates'][0];

    makeCustody($this->subject->fresh(), '1'); // found after the certificate
    $reopened = clrOf($this->w->hr, $this->subject);
    expect($reopened['status'])->toBe('reopened', 'Q-CL3: a late custody record did not reopen the clearance')
        ->and(collect($reopened['items'])->where('kind', 'custody_record')->where('status', 'pending')->count())->toBe(1);
    Sanctum::actingAs($this->w->hr->fresh());
    $this->postJson("/api/v1/clearances/{$c['id']}/certificate")->assertStatus(422);

    clrFinish($this->x, $this->w->hr, $this->subject);
    Sanctum::actingAs($this->w->hr->fresh());
    $this->postJson("/api/v1/clearances/{$c['id']}/certificate")->assertSuccessful();
    $certs = collect(clrOf($this->w->hr, $this->subject)['certificates']);
    expect($certs)->toHaveCount(2);
    $new = $certs->firstWhere('id', '!=', $first['id']);
    expect($new['supersedes_id'])->toBe($first['id'])
        ->and(DB::table('employee_documents')->where('id', $first['document_id'])->whereNull('deleted_at')->exists())->toBeTrue('Q-CL3: the old certificate left the employee file');

    expect(clrAddItem($this->w->hr, $c['id'])->status())->toBeIn([200, 201]);
    expect(clrOf($this->w->hr, $this->subject)['status'])->toBe('reopened', 'Q-CL3: a manual item did not reopen the clearance');
});

it('CLR: no complaint data in items or notifications; notifications reach other HR members only, with no custody detail', function () {
    CoreWorld::file($this->w->employee, [$this->w->colleague]);
    $complaint = CoreWorld::file($this->w->colleague, [$this->w->employee]);
    $itemName = (string) DB::table('store_items')->whereIn('id', DB::table('custody_records')->where('holder_employee_id', $this->subject->id)->pluck('item_id'))->value('name_ar');
    Notification::fake();

    clrTerminate($this->w->hr, $this->subject);
    $json = json_encode(clrOf($this->w->hr, $this->subject), JSON_UNESCAPED_UNICODE);
    expect($json)->not->toContain($complaint->id)->not->toContain('complaint')->not->toContain('شكوى');

    $sent = expSentNotifications();
    $toSubject = collect($sent)->filter(fn (array $n): bool => $n[0] === $this->w->employee->id)->count();
    expect($toSubject)->toBe(0, 'CLR: the subject was notified');
    $texts = '';
    foreach ($sent as [$id, $notification, $channels]) {
        $texts .= json_encode(method_exists($notification, 'toArray') ? $notification->toArray(User::query()->find($id) ?? new User) : [], JSON_UNESCAPED_UNICODE);
    }
    expect(collect($sent)->contains(fn (array $n): bool => $n[0] === $this->w->admin->id))->toBeTrue('CLR: the other HR member was not told the clearance opened');
    expect($texts)->not->toContain('شكوى')->not->toContain('complaint')->not->toContain($complaint->id);
    if ($itemName !== '') {
        expect($texts)->not->toContain($itemName, 'CLR: a notification carries custody detail');
    }
});

it('CLR: every add / resolve / issue is audited; the system admin never reads the note', function () {
    clrTerminate($this->w->hr, $this->subject);
    $c = clrOf($this->w->hr, $this->subject);
    $before = DB::table('audit_logs')->count();
    $added = clrAddItem($this->w->hr, $c['id']);
    expect($added->status())->toBeIn([200, 201]);
    expect(DB::table('audit_logs')->count())->toBeGreaterThan($before, 'CLR: adding an item was not audited');
    $itemId = (string) ($added->json('data.id') ?? collect(clrOf($this->w->hr, $this->subject)['items'])->firstWhere('kind', 'manual')['id']);
    $before = DB::table('audit_logs')->count();
    clrResolve($this->w->hr, $c['id'], $itemId)->assertOk();
    expect(DB::table('audit_logs')->count())->toBeGreaterThan($before, 'CLR: resolving an item was not audited');

    Sanctum::actingAs($this->w->sysadmin->fresh());
    $body = (string) $this->getJson('/api/v1/audit-logs?per_page=100')->assertOk()->getContent();
    expect($body)->not->toContain('CLRNOTEMARKER', 'CLR: the system admin reads a clearance note');
});

it('CLR: abilities follow the rules (HR: add_item yes, issue_certificate only when nothing is pending)', function () {
    clrTerminate($this->w->hr, $this->subject);
    $c = clrOf($this->w->hr, $this->subject);
    expect($c['abilities']['add_item'] ?? null)->toBeTrue()
        ->and($c['abilities']['issue_certificate'] ?? null)->toBeFalse();
    $custody = collect($c['items'])->firstWhere('kind', 'custody_record');
    expect($custody['abilities']['resolve'] ?? null)->toBeFalse('CLR: a custody item offers a manual resolve');

    clrFinish($this->x, $this->w->hr, $this->subject);
    expect(clrOf($this->w->hr, $this->subject)['abilities']['issue_certificate'] ?? null)->toBeTrue();
});

beforeEach(fn () => Storage::fake('local'));
